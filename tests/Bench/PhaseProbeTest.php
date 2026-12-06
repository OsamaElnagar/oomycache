<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Oomycache\Oomycache\Cache\QueryCacheEngine;
use Oomycache\Oomycache\Events\QueryCacheHit;
use Oomycache\Oomycache\Query\QueryContext;
use Workbench\App\Models\Product;

/**
 * Phase-level decomposition of one cache hit, instrumented inline because no
 * sampling profiler (xdebug/excimer/spx/perf) is installed on this host.
 */
it('decomposes one cache hit into phases', function (): void {
    DB::table('categories')->insert(['name' => 'C', 'is_active' => true]);

    $rows = [];

    for ($i = 1; $i <= 200; $i++) {
        $rows[] = ['sku' => 'B-'.$i, 'name' => 'P '.$i, 'price' => 1.5, 'is_active' => true, 'stock_quantity' => $i, 'category_id' => 1];
    }

    DB::table('products')->insert($rows);

    $engine = app(QueryCacheEngine::class);
    $suffix = 'phase:'.bin2hex(random_bytes(6));

    $build = fn () => Product::query()->cacheKey($suffix)->where('is_active', true)->orderBy('id')->limit(50);

    // Warm the entry.
    $build()->get();
    $engine->resetRuntimeState();

    $n = 3000;
    $phases = [];
    $samples = [];

    for ($i = 0; $i < $n; $i++) {
        $engine->resetRuntimeState();

        $t0 = hrtime(true);
        $builder = $build();
        $t1 = hrtime(true);

        $context = QueryContext::capture($builder, 'get', ['*'], $engine->optionsFor(Product::class), ['key_suffix' => $suffix]);
        $t2 = hrtime(true);

        $decision = $engine->decide($context);
        $t3 = hrtime(true);

        $engine->remember($context, function (): void {
            throw new RuntimeException('unexpected miss');
        });
        $t4 = hrtime(true);

        $samples[] = [
            'build' => $t1 - $t0,
            'capture' => $t2 - $t1,
            'decide' => $t3 - $t2,
            'remember' => $t4 - $t3,
        ];
    }

    foreach (['build', 'capture', 'decide', 'remember'] as $phase) {
        $values = array_column($samples, $phase);
        sort($values);
        $phases[$phase] = [
            'mean_ns' => round(array_sum($values) / count($values), 1),
            'p50_ns' => $values[(int) (count($values) * 0.5)],
            'p95_ns' => $values[(int) (count($values) * 0.95)],
        ];
    }

    // Warm-memo remember (no store read, no decode).
    $context = QueryContext::capture($build(), 'get', ['*'], $engine->optionsFor(Product::class), ['key_suffix' => $suffix]);
    $engine->remember($context, fn () => null);

    $t0 = hrtime(true);

    for ($i = 0; $i < $n; $i++) {
        $engine->remember($context, fn () => null);
    }

    $phases['remember_memo_hit'] = ['mean_ns' => round((hrtime(true) - $t0) / $n, 1)];

    // decide() alone, repeated (tenant + config + pattern cost).
    $t0 = hrtime(true);

    for ($i = 0; $i < $n; $i++) {
        $engine->decide($context);
    }

    $phases['decide_repeat'] = ['mean_ns' => round((hrtime(true) - $t0) / $n, 1)];

    // Event dispatch cost (hit event + stats listener).
    $dispatcher = app('events');
    $t0 = hrtime(true);

    for ($i = 0; $i < $n; $i++) {
        $dispatcher->dispatch(new QueryCacheHit(Product::class, 'get', 'k'));
    }

    $phases['dispatch_hit_no_stats'] = ['mean_ns' => round((hrtime(true) - $t0) / $n, 1)];

    config(['oomycache.stats.enabled' => true]);

    $t0 = hrtime(true);

    for ($i = 0; $i < $n; $i++) {
        $dispatcher->dispatch(new QueryCacheHit(Product::class, 'get', 'k'));
    }

    $phases['dispatch_hit_with_stats'] = ['mean_ns' => round((hrtime(true) - $t0) / $n, 1)];
    config(['oomycache.stats.enabled' => false]);

    // Full uncached read for reference.
    $t0 = hrtime(true);

    for ($i = 0; $i < 500; $i++) {
        Product::query()->dontCache()->where('is_active', true)->orderBy('id')->limit(50)->get();
    }

    $phases['dont_cache_get_50'] = ['mean_ns' => round((hrtime(true) - $t0) / 500, 1)];

    file_put_contents(
        dirname(__DIR__, 2).'/build/bench/phases.json',
        json_encode($phases, JSON_PRETTY_PRINT),
    );

    expect($phases)->toHaveKey('capture');
});
