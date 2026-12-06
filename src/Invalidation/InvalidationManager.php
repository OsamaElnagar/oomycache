<?php

declare(strict_types=1);

namespace Oomycache\Oomycache\Invalidation;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Oomycache\Oomycache\Cache\QueryCacheEngine;
use Throwable;

/**
 * Translates Eloquent write events into table version bumps. Invalidations
 * that happen inside a transaction are deferred until commit; a failed flush
 * is a correctness incident, not a silent miss.
 */
final class InvalidationManager
{
    /**
     * Write events that must bump a table version token.
     *
     * @var list<string>
     */
    private const array EVENTS = ['saved', 'deleted', 'restored', 'forceDeleted'];

    /**
     * Model classes wired to the dispatcher of THIS app instance.
     *
     * @var array<string, true>
     */
    private array $listening = [];

    /**
     * Every class that has ever booted with the trait.
     *
     * Deliberately static: Eloquent keeps its own static `$booted` map, so in a
     * process that builds a second application (Testbench, a swapped
     * dispatcher, Octane's reload path) the trait boot hook does not run again.
     * Without a registry the new dispatcher would receive no listeners and
     * invalidation would silently stop — a stale-read bug, not a miss.
     *
     * @var array<string, true>
     */
    private static array $known = [];

    /**
     * The manager of the current app instance, if one exists yet.
     */
    private static ?self $active = null;

    public function __construct(
        private readonly QueryCacheEngine $engine,
        private readonly Dispatcher $events,
    ) {
        self::$active = $this;
    }

    /**
     * Record a model class and wire it to the live dispatcher when there is one.
     *
     * Called from HasQueryCache::bootHasQueryCache(), so it must not need the
     * container: a model can boot before this package has registered anything.
     */
    public static function remember(string $modelClass): void
    {
        self::$known[$modelClass] = true;

        self::$active?->listenFor($modelClass);
    }

    /**
     * Wire every class remembered before this manager existed, and any that
     * booted while no manager was available.
     */
    public function register(): void
    {
        foreach (array_keys(self::$known) as $modelClass) {
            $this->listenFor($modelClass);
        }
    }

    /**
     * Wire one model class to its write events.
     *
     * Called from HasQueryCache::bootHasQueryCache() the first time a cacheable
     * model boots. Concrete event names (`eloquent.saved: App\Models\X`) are an
     * array lookup in the dispatcher, while the previous single `eloquent.*`
     * wildcard made *every* model event in the application — including the
     * one-per-row `retrieved` that hydration fires — pay a Str::is() scan
     * (~736 ns measured) plus the listener closure.
     *
     * Only trait models are wired: implementing QueryCacheable by hand caches
     * nothing (the caching builders come from the trait), so such a model has
     * no cached read whose entries could go stale.
     */
    public function listenFor(string $modelClass): void
    {
        if (isset($this->listening[$modelClass])) {
            return;
        }

        $this->listening[$modelClass] = true;

        foreach (self::EVENTS as $event) {
            // A non-wildcard listener receives the payload spread as
            // arguments, so this is `(Model $model)` — not the
            // `($eventName, $payload)` shape a wildcard listener gets.
            $this->events->listen(
                'eloquent.'.$event.': '.$modelClass,
                function (mixed $model) use ($event): void {
                    $this->handleModelEvent($model, $event);
                },
            );
        }
    }

    public function handleModelEvent(mixed $model, string $event): void
    {
        if (! $model instanceof Model) {
            return;
        }

        // Memoized class check (~73 ns) instead of class_uses_recursive()
        // (~3.4 µs) per write; it also honours cache.skip_models, whose models
        // are never cached and therefore need no token bump.
        if (! $this->engine->isCacheableModel($model::class)) {
            return;
        }

        $this->flushModel($model, $event);
    }

    public function flushModel(Model $model, string $reason = 'write'): void
    {
        $connection = $model->getConnection();
        $table = $model->getTable();
        $connectionName = $connection->getName();

        $flush = function () use ($table, $connectionName, $reason): mixed {
            try {
                return $this->engine->flushTable($table, $connectionName, $reason);
            } catch (Throwable $exception) {
                if ((bool) config('oomycache.safety.log_invalidation_failures', true)) {
                    logger()->critical('OoMyCache invalidation failed.', [
                        'table' => $table,
                        'connection' => $connectionName,
                        'reason' => $reason,
                        'exception' => $exception::class,
                        'message' => $exception->getMessage(),
                    ]);
                }

                // Invalidation failures are correctness incidents: loud by
                // default. `fail_silently` only covers cache read/write paths;
                // this dedicated key is the explicit opt-out for operators who
                // accept stale entries during a cache-store outage.
                if ((bool) config('oomycache.safety.throw_on_invalidation_failure', true)) {
                    throw $exception;
                }

                return null;
            }
        };

        if ($this->deferToCommit() && $connection->transactionLevel() > 0) {
            $connection->afterCommit($flush);

            return;
        }

        $flush();
    }

    private function deferToCommit(): bool
    {
        return (bool) config('oomycache.safety.invalidate_after_commit', true);
    }
}
