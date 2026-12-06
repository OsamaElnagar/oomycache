<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Oomycache\Oomycache\Cache\QueryCacheEngine;
use Oomycache\Oomycache\Query\Fingerprint;
use Oomycache\Oomycache\Query\QueryContext;
use Workbench\App\Models\Product;

it('decomposes QueryContext::capture', function (): void {
    DB::table('categories')->insert(['name' => 'C', 'is_active' => true]);
    DB::table('products')->insert(['sku' => 'B-1', 'name' => 'P', 'price' => 1.5, 'is_active' => true, 'stock_quantity' => 1, 'category_id' => 1]);

    $engine = app(QueryCacheEngine::class);
    $builder = Product::query()->where('is_active', true)->orderBy('id')->limit(50);
    $scoped = $builder->applyScopes();
    $base = $scoped->getQuery();
    $model = $builder->getModel();
    $options = $engine->optionsFor(Product::class);

    $bench = function (Closure $fn, int $n = 50000): array {
        for ($i = 0; $i < 300; $i++) {
            $fn();
        }
        $s = hrtime(true);
        for ($i = 0; $i < $n; $i++) {
            $fn();
        }

        return ['ns' => round((hrtime(true) - $s) / $n, 1)];
    };

    $out = [];
    $out['get_table'] = $bench(fn () => $model->getTable());
    $out['get_connection'] = $bench(fn () => $model->getConnection());
    $out['get_connection_name_via_connection'] = $bench(fn () => $model->getConnection()->getName());
    $out['transaction_level'] = $bench(fn () => $model->getConnection()->transactionLevel());
    $out['to_sql'] = $bench(fn () => $base->toSql());
    $out['get_bindings'] = $bench(fn () => $base->getBindings());
    $out['canonicalize_bindings'] = $bench(fn () => Fingerprint::canonicalizeBindings($base->getBindings()));
    $out['get_eager_loads'] = $bench(fn () => $scoped->getEagerLoads());
    $out['dependency_relations'] = $bench(fn () => $builder->dependencyRelations());
    $out['table_recorder_tables'] = $bench(fn () => $base->tableRecorder()->tables());
    $out['capture_total'] = $bench(fn () => QueryContext::capture($builder, 'get', ['*'], $options), 20000);
    $out['class_exists'] = $bench(fn () => class_exists(Product::class));

    file_put_contents(dirname(__DIR__, 2).'/build/bench/capture-probe.json', json_encode($out, JSON_PRETTY_PRINT));
    expect($out)->toHaveKey('capture_total');
});
