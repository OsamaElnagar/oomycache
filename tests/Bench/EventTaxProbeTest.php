<?php

declare(strict_types=1);

use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Workbench\App\Models\Product;

/**
 * A/B evidence for the invalidation listener wiring.
 *
 * Before: one `eloquent.*` wildcard listener, so every model event in the
 * application (including the `retrieved` event fired once per hydrated row)
 * resolved a wildcard and ran Str::is() against it.
 *
 * After: concrete `eloquent.saved: App\Models\X` listeners registered when the
 * model boots. `retrieved` has no listener at all.
 *
 * Both wirings are measured in the same process so the comparison is not
 * affected by machine drift.
 */
it('measures the invalidation dispatch tax per wiring', function (): void {
    DB::table('categories')->insert(['name' => 'Event category', 'is_active' => true]);
    DB::table('products')->insert([
        'sku' => 'EVENT-1',
        'name' => 'Event product',
        'price' => 1.5,
        'is_active' => true,
        'stock_quantity' => 1,
        'category_id' => 1,
    ]);

    // Booting the model registers its concrete write listeners.
    $model = Product::query()->dontCache()->firstOrFail();

    $bench = function (Closure $fn, int $iterations): float {
        for ($i = 0; $i < min(500, $iterations); $i++) {
            $fn();
        }

        $start = hrtime(true);

        for ($i = 0; $i < $iterations; $i++) {
            $fn();
        }

        return round((hrtime(true) - $start) / $iterations, 1);
    };

    $dispatcher = app('events');
    $retrieved = 'eloquent.retrieved: '.Product::class;

    $current = $bench(fn () => $dispatcher->dispatch($retrieved, [$model]), 50_000);

    // Rebuild the previous wiring: a single wildcard listener and nothing
    // concrete. A brand-new dispatcher keeps the real one untouched.
    $legacy = new Dispatcher(app());
    $legacy->listen('eloquent.*', static fn (): null => null);

    $wildcard = $bench(fn () => $legacy->dispatch($retrieved, [$model]), 50_000);

    // Write path, on the real dispatcher (this actually bumps a token).
    $saved = 'eloquent.saved: '.Product::class;
    $save = $bench(fn () => $dispatcher->dispatch($saved, [$model]), 2_000);

    $out = [
        'retrieved_dispatch_current_ns' => $current,
        'retrieved_dispatch_wildcard_ns' => $wildcard,
        'retrieved_delta_ns' => round($wildcard - $current, 1),
        'retrieved_listeners_current' => count($dispatcher->getListeners($retrieved)),
        'retrieved_listeners_wildcard' => count($legacy->getListeners($retrieved)),
        'saved_dispatch_current_ns' => $save,
        'saved_listeners_current' => count($dispatcher->getListeners($saved)),
        'hydrate_50_retrieved_ns_current' => round($current * 50, 0),
        'hydrate_50_retrieved_ns_wildcard' => round($wildcard * 50, 0),
    ];

    $directory = dirname(__DIR__, 2).'/build/bench';

    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }

    file_put_contents($directory.'/event-tax.json', json_encode($out, JSON_PRETTY_PRINT));

    // The wildcard wiring resolves a listener for the per-row event; the
    // concrete wiring resolves none.
    expect($out['retrieved_listeners_current'])->toBe(0)
        ->and($out['retrieved_listeners_wildcard'])->toBe(1);
});
