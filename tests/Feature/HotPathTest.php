<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Oomycache\Oomycache\Cache\QueryCacheEngine;
use Oomycache\Oomycache\Contracts\TenantResolver;
use Oomycache\Oomycache\Contracts\VersionSnapshotStore;
use Oomycache\Oomycache\Contracts\VersionStore;
use Oomycache\Oomycache\Events\QueryCacheBypassed;
use Oomycache\Oomycache\Invalidation\InvalidationManager;
use Oomycache\Oomycache\Payload\ArrayPayloadCodec;
use Oomycache\Oomycache\Query\QueryContext;
use Oomycache\Oomycache\Tests\Fixtures\CountingGrammar;
use Oomycache\Oomycache\Tests\Fixtures\CountingProduct;
use Oomycache\Oomycache\Tests\Fixtures\MutableTenantResolver;
use Oomycache\Oomycache\Tests\Fixtures\PlainProduct;
use Oomycache\Oomycache\Tests\Fixtures\RecordingVersionStore;
use Workbench\App\Models\Product;

beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'oomycache.store' => null,
        'oomycache.ttl_jitter' => 0.0,
        'oomycache.safety.skip_reads_in_transactions' => false,
        'oomycache.safety.invalidate_after_commit' => false,
        'oomycache.cache.skip_models' => [],
    ]);

    CountingProduct::$constructions = 0;
    CountingProduct::$tableCalls = 0;
    CountingGrammar::$selects = 0;

    DB::table('categories')->insert(['name' => 'Hot path category', 'is_active' => true]);

    $rows = [];

    for ($i = 1; $i <= 5; $i++) {
        $rows[] = [
            'sku' => 'HOT-'.$i,
            'name' => 'Hot product '.$i,
            'price' => 10.5,
            'is_active' => true,
            'stock_quantity' => $i,
            'category_id' => 1,
        ];
    }

    DB::table('products')->insert($rows);
});

function hotPathSeedResolver(int &$resolutions): MutableTenantResolver
{
    $resolver = new MutableTenantResolver;

    app()->bind(TenantResolver::class, function () use (&$resolutions, $resolver): TenantResolver {
        $resolutions++;

        return $resolver;
    });

    return $resolver;
}

/**
 * Cache-table statements (SQL + bindings) executed by one callback.
 *
 * @return list<array{sql: string, bindings: list<mixed>}>
 */
function hotPathCacheTableStatements(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();
    } finally {
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $statements = [];

    foreach ($log as $entry) {
        $sql = (string) $entry['query'];

        if (str_contains($sql, '"cache"')) {
            $statements[] = ['sql' => $sql, 'bindings' => array_values((array) $entry['bindings'])];
        }
    }

    return $statements;
}

it('compiles the statement once instead of twice on a bypassed read', function (): void {
    DB::connection('testing')->setQueryGrammar(new CountingGrammar(DB::connection('testing')));

    Product::withoutQueryCache(fn () => Product::query()->limit(5)->get());

    // Capture (used only to build the cache key) compiled the SQL a second time
    // before the bypass fast-path existed; executing the query needs exactly one.
    expect(CountingGrammar::$selects)->toBe(1);
});

it('compiles the statement twice on a cacheable read and once on a hit', function (): void {
    DB::connection('testing')->setQueryGrammar(new CountingGrammar(DB::connection('testing')));

    Product::query()->cacheKey('hot:compile')->where('is_active', true)->limit(5)->get();
    expect(CountingGrammar::$selects)->toBe(2);

    CountingGrammar::$selects = 0;

    Product::query()->cacheKey('hot:compile')->where('is_active', true)->limit(5)->get();
    expect(CountingGrammar::$selects)->toBe(1);
});

it('reports the same bypass reason for every pre-classified path', function (string $reason, Closure $run): void {
    Event::fake([QueryCacheBypassed::class]);

    $run();

    Event::assertDispatched(
        QueryCacheBypassed::class,
        fn (QueryCacheBypassed $event): bool => $event->reason === $reason,
    );
})->with([
    'explicit bypass' => ['explicit-bypass', fn () => Product::withoutQueryCache(fn () => Product::query()->get())],
    'globally disabled' => ['globally-disabled', function (): void {
        config(['oomycache.enabled' => false]);
        app(QueryCacheEngine::class)->forgetOptions();
        Product::query()->get();
    }],
    'read intent disabled' => ['reads-disabled', function (): void {
        config(['oomycache.cache.reads' => false]);
        app(QueryCacheEngine::class)->forgetOptions();
        Product::query()->get();
    }],
    'pessimistic lock' => ['pessimistic-lock', fn () => Product::query()->lockForUpdate()->get()],
]);

it('reports a transaction bypass without capturing the query', function (): void {
    config(['oomycache.safety.skip_reads_in_transactions' => true]);

    Event::fake([QueryCacheBypassed::class]);
    DB::connection('testing')->setQueryGrammar(new CountingGrammar(DB::connection('testing')));

    DB::transaction(function (): void {
        Product::query()->limit(5)->get();
    });

    Event::assertDispatched(
        QueryCacheBypassed::class,
        fn (QueryCacheBypassed $event): bool => $event->reason === 'transaction',
    );

    // One compile for the executed statement; the key-building capture is skipped.
    expect(CountingGrammar::$selects)->toBe(1);
});

it('resolves the model table once per capture', function (): void {
    $builder = CountingProduct::query();
    $engine = app(QueryCacheEngine::class);

    CountingProduct::$tableCalls = 0;

    QueryContext::capture($builder, 'get', ['*'], $engine->optionsFor(CountingProduct::class));

    // Used to look the table up twice (once for the dependency list, once for
    // the context's own `table`); hydration re-lookups are Eloquent's own.
    expect(CountingProduct::$tableCalls)->toBe(1);
});

it('hydrates a cached payload with one model construction per row', function (): void {
    $models = CountingProduct::query()->dontCache()->limit(5)->get();
    $payload = app(ArrayPayloadCodec::class)->encode($models);

    CountingProduct::$constructions = 0;

    /** @var Collection<int, CountingProduct> $decoded */
    $decoded = app(ArrayPayloadCodec::class)->decode($payload);

    // One shared prototype plus one per row. Re-creating a fresh instance per
    // row (as the codec did before) doubled this to 10.
    $codecConstructions = CountingProduct::$constructions;

    expect($codecConstructions)->toBe(6)
        ->and($decoded->count())->toBe(5)
        ->and($decoded->pluck('sku')->all())->toBe($models->pluck('sku')->all());

    CountingProduct::$constructions = 0;

    CountingProduct::hydrate($models->map(fn ($model): array => $model->getAttributes())->all());

    // Parity with Eloquent's own hydration: the codec is no longer the slower path.
    expect($codecConstructions)->toBeLessThanOrEqual(CountingProduct::$constructions);
});

it('round-trips eager-loaded relations through the payload codec', function (): void {
    $product = Product::query()->dontCache()->with('category')->firstOrFail();

    $payload = app(ArrayPayloadCodec::class)->encode($product);
    $decoded = app(ArrayPayloadCodec::class)->decode($payload);

    expect($decoded)->toBeInstanceOf(Product::class)
        ->and($decoded->getKey())->toBe($product->getKey())
        ->and($decoded->category?->getKey())->toBe($product->category?->getKey())
        ->and($decoded->getAttributes())->toBe($product->getAttributes());
});

it('resolves the tenant resolver from the container once per process', function (): void {
    $resolutions = 0;
    hotPathSeedResolver($resolutions);

    $engine = app(QueryCacheEngine::class);

    for ($i = 0; $i < 3; $i++) {
        Product::query()->cacheKey('hot:tenant:'.$i)->get();
    }

    expect($resolutions)->toBe(1);

    // A request/job boundary releases it, so Octane and queue workers keep
    // observing a resolver that changed between requests.
    $engine->resetRuntimeState();

    Product::query()->cacheKey('hot:tenant:after')->get();

    expect($resolutions)->toBe(2);
});

it('still calls resolve() per query so tenant switches stay isolated', function (): void {
    $resolutions = 0;
    $resolver = hotPathSeedResolver($resolutions);

    $resolver->tenant('tenant-a');
    Product::query()->orderBy('id')->get();

    $resolver->tenant('tenant-b');

    DB::flushQueryLog();
    DB::enableQueryLog();
    Product::query()->orderBy('id')->get();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    DB::flushQueryLog();

    expect($queries)->toBeGreaterThan(0)
        ->and($resolutions)->toBe(1);
});

it('honours skip_models changes after forgetOptions', function (): void {
    $engine = app(QueryCacheEngine::class);

    expect($engine->isCacheableModel(Product::class))->toBeTrue();

    config(['oomycache.cache.skip_models' => [Product::class]]);

    expect($engine->isCacheableModel(Product::class))->toBeTrue();

    $engine->forgetOptions();

    expect($engine->isCacheableModel(Product::class))->toBeFalse();
});

it('registers concrete write listeners instead of an eloquent wildcard', function (): void {
    // Booting the model is what wires it up.
    Product::query()->dontCache()->first();

    $dispatcher = app('events');

    expect($dispatcher->getListeners('eloquent.saved: '.Product::class))->toHaveCount(1)
        ->and($dispatcher->getListeners('eloquent.deleted: '.Product::class))->toHaveCount(1)
        ->and($dispatcher->getListeners('eloquent.forceDeleted: '.Product::class))->toHaveCount(1)
        // The removed `eloquent.*` wildcard used to match this, so every
        // hydrated row resolved a listener and ran Str::is() (~736 ns).
        ->and($dispatcher->getListeners('eloquent.retrieved: '.Product::class))->toBeEmpty()
        ->and($dispatcher->getListeners('eloquent.saved: '.PlainProduct::class))->toBeEmpty();
});

it('re-wires a model onto a replaced dispatcher', function (): void {
    // Boots the model and wires it to the current dispatcher.
    Product::query()->dontCache()->first();

    // Eloquent's own `$booted` map is static, so a second app in this process
    // never runs the trait boot hook again. Without the class registry the
    // replacement dispatcher would get no listeners and invalidation would
    // silently stop — stale reads, not a miss.
    $replacement = new Dispatcher(app());
    app()->instance('events', $replacement);
    app()->forgetInstance(InvalidationManager::class);

    app(InvalidationManager::class);

    expect($replacement->getListeners('eloquent.saved: '.Product::class))->toBeEmpty();

    app(InvalidationManager::class)->register();

    expect($replacement->getListeners('eloquent.saved: '.Product::class))->toHaveCount(1)
        ->and($replacement->getListeners('eloquent.deleted: '.Product::class))->toHaveCount(1);
});

it('does not bump a version token when nothing about the write is cached', function (): void {
    $versions = app(VersionStore::class);
    $before = $versions->get('products', 'testing');

    PlainProduct::query()->create([
        'sku' => 'PLAIN-1',
        'name' => 'Uncached product',
        'price' => 1.0,
        'is_active' => true,
        'stock_quantity' => 1,
        'category_id' => 1,
    ]);

    // A model without the trait caches nothing, so there is no entry to
    // invalidate; the old wildcard listener bumped its table anyway.
    expect($versions->get('products', 'testing'))->toBe($before);

    Product::query()->create([
        'sku' => 'CACHED-1',
        'name' => 'Cached product',
        'price' => 1.0,
        'is_active' => true,
        'stock_quantity' => 1,
        'category_id' => 1,
    ]);

    expect($versions->get('products', 'testing'))->not->toBe($before);
});

it('skips the token bump for a skip_models model', function (): void {
    config(['oomycache.cache.skip_models' => [Product::class]]);
    app(QueryCacheEngine::class)->forgetOptions();

    $versions = app(VersionStore::class);
    $before = $versions->get('products', 'testing');

    Product::query()->create([
        'sku' => 'SKIPPED-1',
        'name' => 'Skipped product',
        'price' => 1.0,
        'is_active' => true,
        'stock_quantity' => 1,
        'category_id' => 1,
    ]);

    // Its reads bypass the cache entirely, so a bump would only cost a write.
    expect($versions->get('products', 'testing'))->toBe($before);
});

it('keeps memoized cacheability across resetRuntimeState', function (): void {
    $engine = app(QueryCacheEngine::class);

    expect($engine->isCacheableModel(Product::class))->toBeTrue();

    $engine->resetRuntimeState();

    expect($engine->isCacheableModel(Product::class))->toBeTrue()
        ->and($engine->isCacheableModel(stdClass::class))->toBeFalse();
});

it('reads every version token in one cache-store statement', function (): void {
    config([
        'cache.default' => 'database',
        'cache.stores.database' => [
            'driver' => 'database',
            'table' => 'cache',
            'connection' => 'testing',
            'lock_table' => 'cache_locks',
            'lock_connection' => 'testing',
        ],
        'oomycache.store' => 'database',
    ]);

    DB::statement('create table if not exists cache (key varchar primary key not null, value text not null, expiration integer not null)');
    DB::statement('create table if not exists cache_locks (key varchar primary key not null, owner varchar not null, expiration integer not null)');

    $read = fn (string $suffix = 'hot:statements') => Product::query()->cacheKey($suffix)->orderBy('id')->get();

    // Cold read: stores the payload and both version tokens.
    $read();

    $engine = app(QueryCacheEngine::class);
    $engine->resetRuntimeState();

    $statements = hotPathCacheTableStatements(fn (): Collection => $read());

    // Global token and table token in one multi-key read, then the payload.
    // Reading each token separately made this three statements.
    expect($statements)->toHaveCount(2)
        ->and($statements[0]['sql'])->toContain('in (?, ?)')
        ->and($statements[0]['bindings'])->toHaveCount(2)
        ->and($statements[1]['bindings'])->toHaveCount(1);

    // The batched read returned the tokens that were already stored: the entry
    // stays reachable instead of being re-keyed (and re-missed) every read.
    $engine->resetRuntimeState();

    expect(hotPathCacheTableStatements(fn (): Collection => $read()))->toHaveCount(2)
        ->and($read())->toHaveCount(5);
});

it('falls back to one store read per token for a custom VersionStore', function (): void {
    $store = new RecordingVersionStore;

    app()->instance(VersionStore::class, $store);
    app()->forgetInstance(QueryCacheEngine::class);

    // Only the batched capability is optional: a custom VersionStore without it
    // must still key and hit correctly, at one read per token.
    expect($store)->not->toBeInstanceOf(VersionSnapshotStore::class);

    DB::connection('testing')->setQueryGrammar(new CountingGrammar(DB::connection('testing')));

    $read = fn (): Collection => Product::query()->cacheKey('hot:fallback')->orderBy('id')->get();

    // Cold read: one get() for the dependency table and one global() call.
    $read();

    expect($store->globalReads)->toBe(1)
        ->and($store->tableReads)->toHaveCount(1)
        ->and($store->tableReads[0])->toEndWith('|products');

    // Memoized afterwards, so a second read in the same request asks the store
    // for nothing.
    $read();

    expect($store->globalReads)->toBe(1)
        ->and($store->tableReads)->toHaveCount(1);

    // A fresh request reads both tokens again through the fallback. They are the
    // same strings the entry was keyed with, so the payload is a hit: one
    // compiled statement (the key), not two (key + execution).
    app(QueryCacheEngine::class)->resetRuntimeState();
    CountingGrammar::$selects = 0;

    expect($read())->toHaveCount(5)
        ->and(CountingGrammar::$selects)->toBe(1)
        ->and($store->globalReads)->toBe(2)
        ->and($store->tableReads)->toHaveCount(2);
});
