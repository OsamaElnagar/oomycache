<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Oomycache\Oomycache\Payload\ArrayPayloadCodec;
use Workbench\App\Models\Product;

it('A/B decodes the same payload with the current and the previous hydrate strategy', function (): void {
    DB::table('categories')->insert(['name' => 'C', 'is_active' => true]);

    $rows = [];
    for ($i = 1; $i <= 200; $i++) {
        $rows[] = ['sku' => 'B-'.$i, 'name' => 'P '.$i, 'price' => 1.5, 'is_active' => true, 'stock_quantity' => $i, 'category_id' => 1];
    }
    DB::table('products')->insert($rows);

    $codec = app(ArrayPayloadCodec::class);
    $models = Product::query()->dontCache()->limit(50)->get();
    $payload = $codec->encode($models);
    $data = json_decode(substr($payload, strlen('OOMYCACHE1:')), true, 512, JSON_THROW_ON_ERROR);
    $items = $data['items'];

    $bench = function (Closure $fn, int $n = 800): float {
        for ($i = 0; $i < 80; $i++) {
            $fn();
        }
        $s = hrtime(true);
        for ($i = 0; $i < $n; $i++) {
            $fn();
        }

        return (hrtime(true) - $s) / $n;
    };

    // Previous strategy: a fresh instance per row, then newFromBuilder on it.
    $previous = $bench(function () use ($items): void {
        $out = [];
        foreach ($items as $item) {
            $model = new Product;
            $out[] = $model->newFromBuilder($item['attributes'], $item['connection'] ?? null);
        }
        new Collection($out);
    });

    // Current strategy: one shared prototype per class.
    $current = $bench(function () use ($items): void {
        $prototype = new Product;
        $out = [];
        foreach ($items as $item) {
            $out[] = $prototype->newFromBuilder($item['attributes'], $item['connection'] ?? null);
        }
        new Collection($out);
    });

    $full = $bench(fn () => $codec->decode($payload));

    $out = [
        'previous_hydrate_50_ns' => round($previous, 0),
        'current_hydrate_50_ns' => round($current, 0),
        'delta_pct' => round(($current - $previous) / $previous * 100, 1),
        'full_decode_50_ns' => round($full, 0),
        'json_decode_ns' => round($bench(fn () => json_decode(substr($payload, strlen('OOMYCACHE1:')), true, 512, JSON_THROW_ON_ERROR), 2000), 0),
    ];

    file_put_contents(dirname(__DIR__, 2).'/build/bench/decode-ab.json', json_encode($out, JSON_PRETTY_PRINT));
    expect($out['current_hydrate_50_ns'])->toBeLessThan($out['previous_hydrate_50_ns']);
});
