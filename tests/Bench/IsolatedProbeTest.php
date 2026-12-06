<?php

declare(strict_types=1);

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\DB;
use Oomycache\Oomycache\Cache\CacheVersionStore;
use Oomycache\Oomycache\Cache\QueryCacheEngine;
use Oomycache\Oomycache\Contracts\QueryCacheable;
use Oomycache\Oomycache\Contracts\TenantResolver;
use Oomycache\Oomycache\Contracts\VersionStore;
use Oomycache\Oomycache\Query\Fingerprint;
use Workbench\App\Models\Product;

/**
 * Second-stage probe: every dependency is resolved ONCE outside the timed
 * loop so the number is the operation itself, not a container lookup.
 */
it('probes isolated hot-path operations', function (): void {
    DB::table('categories')->insert(['name' => 'C', 'is_active' => true]);

    $engine = app(QueryCacheEngine::class);
    $config = app(ConfigRepository::class);
    $resolver = app(TenantResolver::class);
    $versions = app(VersionStore::class);
    $repository = app('cache')->store(null);

    $bench = function (Closure $fn, int $n = 50000): array {
        for ($i = 0; $i < 200; $i++) {
            $fn();
        }

        $s = hrtime(true);

        for ($i = 0; $i < $n; $i++) {
            $fn();
        }

        return ['ns' => round((hrtime(true) - $s) / $n, 1)];
    };

    $out = [];

    // -- config ------------------------------------------------------------
    $out['config_dotted'] = $bench(fn () => $config->get('oomycache.cache.skip_models', []), 100_000);
    $out['config_plain_key'] = $bench(fn () => $config->get('oomycache'), 100_000);
    $out['config_arr_access'] = $bench(function () use ($config) {
        $o = (array) $config->get('oomycache', []);

        return $o['cache']['reads'] ?? null;
    }, 100_000);

    // -- reflection helpers -----------------------------------------------
    $out['class_uses_recursive'] = $bench(fn () => class_uses_recursive(Product::class), 100_000);
    $out['is_subclass_of'] = $bench(fn () => is_subclass_of(Product::class, QueryCacheable::class), 100_000);
    $out['new_reflection_class'] = $bench(fn () => new ReflectionClass(Product::class), 100_000);
    $out['engine_is_cacheable_model'] = $bench(fn () => $engine->isCacheableModel(Product::class), 100_000);

    // -- tenant -------------------------------------------------------------
    $out['tenant_resolver_resolve'] = $bench(fn () => $resolver->resolve(), 100_000);
    $out['container_make_tenant_resolver'] = $bench(fn () => app(TenantResolver::class), 100_000);

    // -- version store ------------------------------------------------------
    $out['version_store_get'] = $bench(fn () => $versions->get('products', 'testing'), 50_000);
    $out['version_store_global'] = $bench(fn () => $versions->global(), 50_000);
    $out['repository_get_small'] = $bench(fn () => $repository->get('missing-key'), 100_000);

    // -- fingerprint --------------------------------------------------------
    $parts = [
        'v' => 1,
        'model' => Product::class,
        'connection' => 'testing',
        'sql' => 'select * from "products" where "is_active" = ? order by "id" asc limit 50',
        'bindings' => [true],
        'columns' => ['*'],
        'eager' => [],
        'tables' => ['products' => 'vabcdef0123456789'],
        'global' => 'v1111111111111111',
        'tenant' => [],
        'intent' => 'get',
        'pagination' => [],
        'suffix' => null,
    ];

    $out['fingerprint_hash'] = $bench(fn () => Fingerprint::hash($parts), 100_000);
    $out['serialize_only'] = $bench(fn () => serialize($parts), 100_000);
    $out['xxh128_only'] = $bench(fn () => hash('xxh128', 'abc'), 100_000);

    // -- query compilation --------------------------------------------------
    $query = Product::query()->where('is_active', true)->orderBy('id')->limit(50);
    $out['to_sql'] = $bench(fn () => $query->getQuery()->toSql(), 50_000);
    $out['apply_scopes'] = $bench(fn () => $query->applyScopes(), 50_000);
    $out['get_connection_name'] = $bench(fn () => $query->getModel()->getConnection()->getName(), 50_000);
    $out['get_bindings'] = $bench(fn () => $query->getQuery()->getBindings(), 100_000);

    file_put_contents(
        dirname(__DIR__, 2).'/build/bench/isolated-probe.json',
        json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    );

    // Keep static analysis honest about CacheVersionStore import.
    expect($versions)->toBeInstanceOf(CacheVersionStore::class);
});
