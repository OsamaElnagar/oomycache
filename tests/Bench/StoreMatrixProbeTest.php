<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Oomycache\Oomycache\Cache\QueryCacheEngine;
use Oomycache\Oomycache\Contracts\VersionStore;
use Workbench\App\Models\Product;

/**
 * Per-store cost of the operations a cached read actually performs.
 *
 * Runs the same measurements against every store this host can drive (array,
 * file, database) and writes one JSON file per store to build/bench/ so the
 * numbers can be diffed between machines/branches.
 *
 * A Redis store needs a PHP client (ext-redis or predis); neither is installed
 * here, so Redis is reported as MISSING rather than guessed.
 */
function storeMatrixBench(Closure $callback, int $iterations): array
{
    for ($i = 0; $i < min(200, $iterations); $i++) {
        $callback();
    }

    $start = hrtime(true);

    for ($i = 0; $i < $iterations; $i++) {
        $callback();
    }

    $elapsed = hrtime(true) - $start;

    return [
        'iterations' => $iterations,
        'ns_per_op' => round($elapsed / $iterations, 1),
    ];
}

function storeMatrixSeed(string $store): Product
{
    DB::table('categories')->insert(['name' => 'Store matrix '.$store, 'is_active' => true]);

    return Product::query()->create([
        'sku' => 'STORE-'.$store,
        'name' => 'Store matrix product',
        'price' => 1.5,
        'is_active' => true,
        'stock_quantity' => 1,
        'category_id' => 1,
    ]);
}

function storeMatrixConfigure(string $store): void
{
    $config = [
        'oomycache.store' => null,
        'oomycache.ttl_jitter' => 0.0,
        'oomycache.safety.skip_reads_in_transactions' => false,
        'oomycache.safety.invalidate_after_commit' => false,
    ];

    if ($store === 'file') {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'oomycache-bench-'.uniqid('', true);

        $config['cache.default'] = 'file';
        $config['cache.stores.file'] = ['driver' => 'file', 'path' => $path];
    } elseif ($store === 'database') {
        Schema::dropIfExists('cache_locks');
        Schema::dropIfExists('cache');

        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->text('value');
            $table->integer('expiration');
        });

        $config['cache.default'] = 'database';
        $config['cache.stores.database'] = [
            'driver' => 'database',
            'connection' => 'testing',
            'table' => 'cache',
            'prefix' => '',
        ];
    } else {
        $config['cache.default'] = 'array';
    }

    config($config);
}

/**
 * @return array<string, int>
 */
function storeMatrixStatements(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    $callback();

    $statements = ['total' => 0, 'cache_table' => 0, 'model_table' => 0];

    foreach (DB::getQueryLog() as $entry) {
        $sql = (string) $entry['query'];
        $statements['total']++;

        if (str_contains($sql, '"cache"')) {
            $statements['cache_table']++;
        }

        if (str_contains($sql, '"products"')) {
            $statements['model_table']++;
        }
    }

    DB::disableQueryLog();
    DB::flushQueryLog();

    return $statements;
}

it('measures the store matrix', function (string $store): void {
    storeMatrixConfigure($store);

    $product = storeMatrixSeed($store);
    $engine = app(QueryCacheEngine::class);
    $versions = app(VersionStore::class);
    $repository = app('cache')->store($store === 'array' ? null : $store);

    $results = [];

    // -- Token reads/bumps: every cached read does two gets, every write a bump.
    $results['version_get'] = storeMatrixBench(fn () => $versions->get('products', 'testing'), 5_000);
    $results['version_global'] = storeMatrixBench(fn () => $versions->global(), 5_000);
    $results['version_bump'] = storeMatrixBench(fn () => $versions->bump('bench_'.$store, 'testing'), 1_000);

    // -- Payload round-trip.
    $key = 'bench:store:'.$store;
    $payload = str_repeat('x', 8_192);
    $repository->put($key, $payload, 300);

    $results['payload_get_hit'] = storeMatrixBench(fn () => $repository->get($key), 5_000);
    $results['payload_get_miss'] = storeMatrixBench(fn () => $repository->get($key.':absent'), 5_000);
    $results['payload_put'] = storeMatrixBench(fn () => $repository->put($key, $payload, 300), 2_000);

    // -- Whole read path: what a request pays on a cold memo (no request memo,
    //    no version memo — the shape of the first read in a request).
    $suffix = 'store:'.$store.':'.bin2hex(random_bytes(4));
    $query = fn () => Product::query()->cacheKey($suffix)->where('is_active', true)->limit(50)->get();

    $engine->resetRuntimeState();
    $query();

    $results['hit_cold_memo'] = storeMatrixBench(function () use ($engine, $query): void {
        $engine->resetRuntimeState();
        $query();
    }, 500);

    $statements = storeMatrixStatements(function () use ($engine, $query): void {
        $engine->resetRuntimeState();
        $query();
    });

    $directory = dirname(__DIR__, 2).'/build/bench';

    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }

    file_put_contents(
        $directory.'/store-'.$store.'.json',
        json_encode([
            'store' => $store,
            'driver' => $repository->getStore()::class,
            'php' => PHP_VERSION,
            'results' => $results,
            'statements_per_first_warm_read' => $statements,
            'payload_bytes' => strlen($payload),
            'rows' => 50,
            'product_id' => $product->getKey(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    );

    expect($results)->toHaveKeys(['version_get', 'payload_get_hit', 'hit_cold_memo'])
        ->and($statements['model_table'])->toBe(0);

    if ($store === 'file') {
        Cache::store('file')->flush();
        File::deleteDirectory((string) config('cache.stores.file.path'));
    }
})->with(['array', 'file', 'database']);
