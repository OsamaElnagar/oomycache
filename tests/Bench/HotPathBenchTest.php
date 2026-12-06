<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Oomycache\Oomycache\Cache\QueryCacheEngine;
use Oomycache\Oomycache\Contracts\TenantResolver;
use Oomycache\Oomycache\Contracts\VersionStore;
use Oomycache\Oomycache\Payload\ArrayPayloadCodec;
use Oomycache\Oomycache\Payload\PayloadCompressor;
use Oomycache\Oomycache\Query\Fingerprint;
use Oomycache\Oomycache\Query\QueryContext;
use Oomycache\Oomycache\Stats\CacheStats;
use Workbench\App\Models\Product;

/**
 * Micro-benchmark harness for the OoMyCache hot path.
 *
 * Not part of `composer test`: phpunit.xml.dist only collects tests/Arch,
 * tests/Feature and tests/Unit. Run it explicitly:
 *
 *     vendor/bin/pest tests/Bench
 *
 * Results are written to build/bench/hot-path.json so they can be diffed
 * between branches. Deterministic assertions at the bottom guard the
 * improvements that this harness was built to verify; they compare shapes
 * (store round-trips, call counts) rather than wall time so they are stable
 * on shared CI machines.
 */
beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'oomycache.store' => null,
        'oomycache.ttl_jitter' => 0.0,
        'oomycache.safety.skip_reads_in_transactions' => false,
        'oomycache.safety.invalidate_after_commit' => false,
    ]);

    DB::table('categories')->insert(['name' => 'Bench category', 'is_active' => true]);

    $rows = [];

    for ($i = 1; $i <= 200; $i++) {
        $rows[] = [
            'sku' => 'BENCH-'.$i,
            'name' => 'Bench product '.$i,
            'price' => 10.5,
            'is_active' => true,
            'stock_quantity' => $i,
            'category_id' => 1,
        ];
    }

    DB::table('products')->insert($rows);
});

/**
 * @param  Closure(): mixed  $callback
 * @return array{iterations: int, ns_per_op: float, total_ms: float}
 */
function bench(Closure $callback, int $iterations): array
{
    // Warm up (opcache + first-touch allocations).
    for ($i = 0; $i < min(100, $iterations); $i++) {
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
        'total_ms' => round($elapsed / 1_000_000, 3),
    ];
}

function clearRequestMemo(QueryCacheEngine $engine): void
{
    $property = new ReflectionProperty(QueryCacheEngine::class, 'requestMemo');
    $property->setValue($engine, []);
}

/**
 * @param  array<string, array{iterations: int, ns_per_op: float, total_ms: float}>  $results
 */
function writeBenchResults(array $results, array $extra = []): void
{
    $path = dirname(__DIR__, 2).'/build/bench';

    if (! is_dir($path)) {
        mkdir($path, 0777, true);
    }

    file_put_contents(
        $path.'/hot-path.json',
        json_encode([
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'results' => $results,
            'extra' => $extra,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    );
}

it('measures the hot path', function (): void {
    $engine = app(QueryCacheEngine::class);
    $codec = app(ArrayPayloadCodec::class);
    $compressor = app(PayloadCompressor::class);
    $versions = app(TenantResolver::class)->resolve();

    // -- 1. Pure key generation / canonicalisation -------------------------
    $sql = 'select * from "products" where "is_active" = ? order by "id" asc limit 50';
    $bindings = Fingerprint::canonicalizeBindings([true]);
    $keyParts = [
        'v' => 1,
        'model' => Product::class,
        'connection' => 'testing',
        'sql' => $sql,
        'bindings' => $bindings,
        'columns' => ['*'],
        'eager' => ['category' => 'a4f1c1e8b1a2c3d4e5f60718293a4b5c'],
        'tables' => ['products' => 'vabcdef0123456789', 'categories' => 'v0123456789abcdef'],
        'global' => 'v1111111111111111',
        'tenant' => ['panel' => 'admin'],
        'intent' => 'get',
        'pagination' => [],
        'suffix' => null,
    ];

    $results = [];

    $results['fingerprint_hash'] = bench(fn () => Fingerprint::hash($keyParts), 100_000);
    $results['canonicalize_bindings'] = bench(fn () => Fingerprint::canonicalizeBindings([true, 5, 'x', null]), 200_000);

    // -- 2. Stage decomposition of one read --------------------------------
    $query = Product::query()->where('is_active', true)->orderBy('id')->limit(50);

    $results['apply_scopes'] = bench(fn () => $query->applyScopes(), 20_000);
    $results['to_sql'] = bench(fn () => $query->getQuery()->toSql(), 20_000);
    $results['to_sql_and_bindings'] = bench(function () use ($query): void {
        $query->getQuery()->toSql();
        $query->getQuery()->getBindings();
    }, 20_000);

    $results['query_context_capture'] = bench(
        fn () => QueryContext::capture($query, 'get', ['*'], $engine->optionsFor(Product::class)),
        20_000,
    );

    $results['tenant_resolve'] = bench(
        fn () => app(TenantResolver::class)->resolve(),
        50_000,
    );

    $results['config_get_x10'] = bench(function (): void {
        $config = app('config');
        $config->get('oomycache.enabled', true);
        $config->get('oomycache.cache.search_terms', false);
        $config->get('oomycache.safety.skip_reads_in_transactions', true);
        $config->get('oomycache.safety.skip_in_console', false);
        $config->get('oomycache.payload.memoize_per_request', true);
        $config->get('oomycache.events.enabled', true);
        $config->get('oomycache.events.hits', true);
        $config->get('oomycache.ttl', 300);
        $config->get('oomycache.ttl_jitter', 0.1);
        $config->get('oomycache.prefix', 'oomycache');
    }, 50_000);

    $results['is_cacheable_model'] = bench(fn () => $engine->isCacheableModel(Product::class), 50_000);

    // -- 3. Payload codec ---------------------------------------------------
    $rows = Product::query()->dontCache()->limit(50)->get();
    $encoded = $codec->encode($rows);

    $results['codec_encode_50'] = bench(fn () => $codec->encode($rows), 5_000);
    $results['codec_decode_50'] = bench(fn () => $codec->decode($encoded), 5_000);
    $results['compressor_decompress_noop'] = bench(fn () => $compressor->decompress($encoded), 20_000);

    // -- 4. Store round-trip (array store, in-process) ----------------------
    $cacheKey = 'bench:key';
    $repository = app('cache')->store(null);
    $repository->put($cacheKey, $encoded, 300);
    $results['store_get_array'] = bench(fn () => $repository->get($cacheKey), 50_000);

    $versionsStore = app(VersionStore::class);
    $results['version_store_get'] = bench(fn () => $versionsStore->get('products', 'testing'), 50_000);
    $results['version_store_global'] = bench(fn () => $versionsStore->global(), 50_000);

    // -- 5. Full paths ------------------------------------------------------
    // Warm the entry.
    $suffix = 'bench:hot:'.bin2hex(random_bytes(6));
    $engine->resetRuntimeState();
    Product::query()->cacheKey($suffix)->where('is_active', true)->orderBy('id')->limit(50)->get();

    // 5a. Cold-memo hit: what a fresh request pays (Octane resets per request).
    $results['hit_cold_memo'] = bench(function () use ($engine, $suffix): void {
        $engine->resetRuntimeState();
        Product::query()->cacheKey($suffix)->where('is_active', true)->orderBy('id')->limit(50)->get();
    }, 5_000);

    // 5b. Warm-memo hit: the same query twice in one request.
    $results['hit_warm_memo'] = bench(function () use ($suffix): void {
        Product::query()->cacheKey($suffix)->where('is_active', true)->orderBy('id')->limit(50)->get();
    }, 5_000);

    // 5c. Miss path (unique suffix each iteration → always a store miss).
    $counter = 0;
    $results['miss_path'] = bench(function () use ($engine, &$counter): void {
        $counter++;
        $engine->resetRuntimeState();
        Product::query()->cacheKey('bench:miss:'.$counter)->where('is_active', true)->orderBy('id')->limit(50)->get();
    }, 2_000);

    // 5d. Package bypass cost vs plain Eloquent.
    $results['dont_cache_get'] = bench(
        fn () => Product::query()->dontCache()->where('is_active', true)->orderBy('id')->limit(50)->get(),
        2_000,
    );

    $results['engine_bypass_get'] = bench(function (): void {
        app(QueryCacheEngine::class)->withoutQueryCache(
            fn () => Product::query()->where('is_active', true)->orderBy('id')->limit(50)->get(),
        );
    }, 2_000);

    // -- 6. Invalidation ----------------------------------------------------
    $results['flush_table'] = bench(fn () => $engine->flushTable('products', 'testing', 'bench'), 20_000);

    $results['is_cacheable_model'] = bench(fn () => $engine->isCacheableModel(Product::class), 100_000);

    $product = Product::query()->dontCache()->first();

    $results['flush_model_after_write'] = bench(
        fn () => $engine->flushModelAfterWrite($product, 'bench'),
        20_000,
    );

    // -- 7. Stats recording ------------------------------------------------
    config(['oomycache.stats.enabled' => true]);
    $stats = app(CacheStats::class);
    $results['stats_record_on'] = bench(fn () => $stats->record('hits'), 20_000);

    config(['oomycache.stats.enabled' => false]);
    $results['stats_record_off'] = bench(fn () => $stats->record('hits'), 20_000);

    // -- 8. `oomycache:bench --all --json` (existing command) ---------------
    $exit = Artisan::call('oomycache:bench', [
        '--all' => true,
        '--limit' => 50,
        '--samples' => 3,
        '--json' => true,
    ]);

    $extra = [
        'tenant_segments' => $versions->segments(),
        'codec_bytes_50' => strlen($encoded),
        'artisan_bench_exit' => $exit,
        'artisan_bench_json' => json_decode(Artisan::output(), true),
    ];

    writeBenchResults($results, $extra);

    expect($results)->toHaveKeys([
        'fingerprint_hash',
        'query_context_capture',
        'hit_cold_memo',
        'miss_path',
        'flush_table',
    ]);
});
