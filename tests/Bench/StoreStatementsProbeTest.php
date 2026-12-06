<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Oomycache\Oomycache\Cache\QueryCacheEngine;
use Workbench\App\Models\Product;

it('counts cache-store statements per warm read on the database store', function (): void {
    config([
        'cache.default' => 'database',
        'cache.stores.database' => ['driver' => 'database', 'table' => 'cache', 'connection' => 'testing', 'lock_table' => 'cache_locks', 'lock_connection' => 'testing'],
        'oomycache.store' => 'database',
        'oomycache.ttl_jitter' => 0.0,
    ]);

    DB::statement('create table if not exists cache (key varchar primary key not null, value text not null, expiration integer not null)');
    DB::statement('create table if not exists cache_locks (key varchar primary key not null, owner varchar not null, expiration integer not null)');

    DB::table('categories')->insert(['name' => 'C', 'is_active' => true]);
    DB::table('products')->insert(['sku' => 'B-1', 'name' => 'P', 'price' => 1.5, 'is_active' => true, 'stock_quantity' => 1, 'category_id' => 1]);

    // Cold read populates the entry (and the two version tokens).
    Product::query()->cacheKey('db:1')->get();

    app(QueryCacheEngine::class)->resetRuntimeState();

    DB::flushQueryLog();
    DB::enableQueryLog();
    Product::query()->cacheKey('db:1')->get();
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    $classify = static function (string $sql): string {
        $sql = strtolower($sql);

        return match (true) {
            str_contains($sql, 'cache_locks') => 'lock',
            str_contains($sql, '"cache"') || str_contains($sql, 'cache ') => 'cache',
            default => 'app',
        };
    };

    $out = [
        'total' => count($log),
        'by_kind' => array_count_values(array_map(static fn (array $e): string => $classify((string) $e['query']), $log)),
        'statements' => array_map(static fn (array $e): string => substr((string) $e['query'], 0, 90), $log),
    ];

    file_put_contents(dirname(__DIR__, 2).'/build/bench/db-store-statements.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    expect($out['total'])->toBeGreaterThan(0);
});
