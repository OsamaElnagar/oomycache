# Release Notes

## 0.2.0 - 2026-12-06

Performance release. Cache keys, version-token values and config keys are unchanged, so upgrading
invalidates nothing and needs no migration. The measurements behind each row are in
[`docs/implementation/benchmark-and-launch.md`](docs/implementation/benchmark-and-launch.md) §3a.

### Added

- `Contracts\VersionSnapshotStore` — an optional capability on top of `VersionStore` that resolves the
  global token plus any number of table tokens in **one** store round-trip:
  `snapshot(array $tables, ?string $connection = null): array{global: string, tables: array<string, string>}`.
  `CacheVersionStore` implements it and its `get()`/`global()` reuse the same batched reader. A custom
  `VersionStore` that does not implement it keeps working unchanged: the engine falls back to one read
  per token.

### Changed

- **Invalidation is wired per cacheable model instead of through one `eloquent.*` wildcard.** Four
  concrete listeners (`saved`, `deleted`, `restored`, `forceDeleted`) are registered for each model
  class that boots with `HasQueryCache`. Observable consequences: `eloquent.retrieved: <Model>` no
  longer has a package listener, and a write to a model without the trait (or listed in
  `oomycache.cache.skip_models`) no longer bumps a table version token and therefore no longer
  dispatches `QueryCacheInvalidated`. Dispatching `retrieved` costs
  924.8 → 754.3 ns per hydrated row (50 rows: 46.2 → 37.7 µs), and the write path no longer calls
  `class_uses_recursive()` per event.
- Version tokens are resolved once per request. The global token and each dependency-table token are
  memoized, and `CacheVersionStore` reads them together through a single `getMultiple()`: the
  database store's **first warm read drops from 3 cache-table statements to 2** (one multi-key token
  read, one payload), later reads in the same request cost none, and a token bump still clears the
  affected memo entry so a write never yields a stale key.
- Per-request memoization of `isCacheableModel()`, tenant resolution and the option set, all
  invalidated by `forgetOptions()` / `resetRuntimeState()`. Three reads used to resolve `TenantResolver`
  six times and now resolve it once.
- `QueryContext::capture()` resolves the model's table and connection once instead of twice.
- The paginator count context is built only when a count is actually requested.
- Payload decoding reuses one prototype model per class for the whole decode instead of building one
  per item: a 5-row payload now constructs 6 models, down from 10.
- Reads that cannot be cached (explicit bypass, `oomycache.enabled = false`, `cache.reads = false`,
  pessimistic locks, transaction bypass) take a preflight fast path that skips context capture, so the
  statement is compiled once instead of twice.

### Fixed

- Invalidation no longer goes silent when the event dispatcher is replaced. Testbench builds a new
  application per test while Eloquent's `$booted` map is static, so the trait boot hook may not run
  again; `InvalidationManager` now keeps a class registry (`remember()` / `register()` / `listenFor()`)
  and can re-wire itself to the live dispatcher.

### Documentation

- `docs/implementation/benchmark-and-launch.md` gained a hot-path section with the measured before/after
  table and an explicit list of what is still expensive (`Query::toSql()` at 14,080–15,707 ns per hit,
  `CacheStats::record()`'s three store operations when stats are enabled, framework hydration at
  11.5–12.1 µs per model).
- `docs/implementation/config-reference.md` documents which state the per-request memo holds and what
  invalidates it.

### Maintenance

- `composer analyse` and `composer test:types` pass `memory_limit=1G`, so PHPStan and Pest type coverage
  run under the default 128 MB CLI limit.
- `tests/Bench/` holds the measurement harness (`vendor/bin/pest tests/Bench`), excluded from
  `phpunit.xml.dist` so it never gates CI or a release.

## 0.1.8 - 2026-11-17

### Fixed

- `oomycache:audit` also ignores Filament `Filter::make()->toggle()` UI state and marks a raw
  `DB::table('x')` write as covered when the same file calls `Oomycache::flushTables(['x'])`.

## 0.1.7 - 2026-11-17

### Fixed

- `oomycache:audit` no longer reports Filament `ToggleColumn::make()->toggle()` UI state as a pivot write.

## 0.1.6 - 2026-11-17

### Changed

- `oomycache:audit` now recognises explicit `Oomycache::flush()` / `flushTables()` calls near a write
  (and file-level `Oomycache::clear()`) and reports them as covered instead of open findings. JSON
  findings include a `covered` flag; the human report separates open from covered findings.

## 0.1.5 - 2026-11-17

### Added

- Unkeyable eager loads and bindings now dispatch a `QueryCacheBypassed` event with the exception's
  machine-readable reason (`unkeyable-relation`, `unkeyable-eager-load`, `unkeyable-binding`) instead
  of silently running uncached. `UnkeyableValueException` exposes the reason, and
  `QueryCacheEngine::dispatchBypassedForModel()` mirrors the existing dispatch methods (honouring
  `oomycache.events.enabled`). The generic `Throwable` fallback remains.
- New read-only `oomycache:audit` command. It scans application PHP files with Symfony Finder and
  groups findings by category (quiet writes, raw DB writes, pivot writes) with `path:line` and a
  hint; `--json` emits structured output. It never executes or modifies application code.
- Config surface: `filament.dashboard.studio_page` (bridge default) and
  `filament.invalidation.flush_all_bulk_actions` (env `OOMYCACHE_FILAMENT_FLUSH_ALL_BULK_ACTIONS`,
  default `true`). Both keys are read by the companion bridge package; core does not change their
  semantics.

### Fixed

- Paginator count coverage for `groupBy()`/`having()` (and union-style) queries: cached
  `getCountForPagination()` results now have a regression test proving they match the uncached count
  and invalidate on a write.

### Documentation

- README Status caveats made explicit (single-host file store, raw/quiet writes need an explicit
  flush, no `Cache::flush()`, transactional reads bypass, optional Filament bridge).
- Security review re-checked 2026-11-17: H1/H2/H3 and M1/M3/M6 fixed; M2/M4/M5/L1/L4/L6/I1/I2
  documented/accepted residuals; baseline verdict retained for traceability.

## 0.1.4 - 2026-11-16

### Added

- `QueryCacheBuilder::cacheNegativeFor(int $ttl)` and a `negativeTtl:` named argument on
  `cacheFor()`. Supplying a per-call negative TTL makes semantically-empty aggregate results
  (a zero `count`/`sum`, `false` from `exists()`, `true` from `doesntExist()`) negative-eligible
  and stores them for that TTL. Without it, default behavior is unchanged: zero counts still use
  the regular TTL and empty collections are still bypassed. `cache.negative_ttl` is now part of
  the model option set (so presets/`queryCacheOptions()` can override it and `forgetOptions()`
  refreshes it).
- Cached `cursorPaginate()`. Pages are keyed by the effective cursor (plus per-page and cursor
  name), the raw `perPage + 1` rows are cached, and the `CursorPaginator` is rebuilt on hits so
  items, `hasMorePages()`, `nextCursor()`, path and cursor name round-trip. Cacheable-model writes
  invalidate cursor pages through the normal table version token.
- `safety.throw_on_invalidation_failure` (default `true`, env `OOMYCACHE_THROW_ON_INVALIDATION_FAILURE`)
  gives operators an explicit, dedicated opt-out for loud invalidation failures in
  `QueryCacheEngine::flushModel()` / `InvalidationManager::flushModel()`. `safety.fail_silently`
  continues to cover **cache read/write paths only**; it never suppresses invalidation failures.
- `filament.dashboard.navigation_badge` (`off` by default) — config surface read by the companion
  bridge package for the studio badge; the core package does not render it.
- Stats counters use atomic `Cache::increment()` (seeded with `Cache::add()`), so concurrent
  requests no longer lose observations and the counters do not rely on cache events. A shared
  `window_start` key makes `snapshot()['window_seconds']` the real age of the counter window, and
  `CacheStats::reset()` starts a fresh window without flushing the application cache.

## 0.1.3 - 2026-11-12

### Fixed

- `QueryCacheBuilder` is now generic (`@template TModel`, `@extends Builder<TModel>`) and
  `HasQueryCache::newEloquentBuilder()` returns `QueryCacheBuilder<static>`. Larastan/PHPStan keep the
  concrete cached model type instead of falling back to `Model`, eliminating hundreds of false
  undefined-property/method errors in host applications.
- `sum()`, `avg()`, `min()` and `max()` accept `Expression` columns as well as strings, matching the
  Laravel builder signatures used by Filament/dashboard widgets.

## 0.1.2 - 2026-11-11

### Fixed

- `QueryCacheInvalidated` / `QueryCacheCleared` events are no longer dispatched while
  `OOMYCACHE_ENABLED=false`; version tokens still bump so re-enabling the cache cannot serve stale
  entries.
- A listener that writes another cached model from an invalidation event no longer recursively
  dispatches invalidation events (the nested write still bumps its table token).
- `cache.invalidation_dedupe_ms` makes the builder-write/model-event dedupe window configurable for
  slow hooks/listeners; default remains 100 ms.
- `rememberQuery()` accepts a per-call `negativeTtl` so an intentionally empty raw result can be
  cached without enabling global negative caching.
- `oomycache:bench --all` discovers and benchmarks every cacheable model, including Testbench/workbench
  applications; the namespace is no longer hardcoded to `App\Models`.

### Documentation

- Bypass-reason precedence (`search-query` before `excluded-pattern`), immutable-model invalidation
  testing, disabled-event behavior and the new config key.

## 0.1.1 - 2026-11-11

### Added

- Production runbook, adoption checklist and deployment/store rollback guidance.
- `scripts/benchmark-stores.ps1` and `scripts/benchmark-stores.sh` for host/store benchmarking.
- `SECURITY.md` and `CONTRIBUTING.md`.
- Agent-guide and Boost-skill links for the production/adoption docs.

## 0.1.0 - 2026-11-11

First stable release of OoMyCache: transparent, correctness-first Eloquent query caching for
Laravel 12/13, with an optional Filament 5 bridge.

### Added

- `HasQueryCache` trait and caching Eloquent/base query builders. Opted-in models cache reads
  (`get`, `first`, `paginate`, aggregates, `pluck`/`value`, eager loads) without resource or
  controller changes.
- O(1) version-token invalidation keyed by connection + table. Model events, mass writes,
  relation/pivot writes and transaction-aware after-commit invalidation work on array, file,
  database, Redis and Memcached stores without tags.
- Dependency-aware keys for eager loads, `withCount`/`withSum`/`withExists`, `has`/`whereHas`,
  joins and subqueries.
- Automatic invalidation for `belongsToMany`, `morphToMany` and `morphedByMany` pivot operations.
- Raw report/dashboard caching via `Oomycache::rememberQuery()` and explicit
  `Oomycache::flushTables()` invalidation.
- Arrays-JSON payloads (Laravel 13 `serializable_classes=false` safe), optional compression,
  chunking with integrity hashing, negative caching, and per-request payload memoization.
- Tenancy-aware keys with fail-closed behavior; optional Filament panel/tenant resolver.
- Per-query API: `cacheFor`, `cacheForForever`, `dontCache`, `cacheKey`, `cacheIf`; per-model
  `queryCacheOptions()` and named presets.
- Commands: `oomycache:status`, `oomycache:clear`, `oomycache:doctor`, `oomycache:bench`,
  `oomycache:prune`.
- `oomycache:status` counters: hits, misses, bypasses, empty-result bypasses, invalidations, clears.
- Optional companion package `osamaelnagar/oomycache-filament`: Query Cache studio, configurable
  navigation, tenant/panel-safe keys, deny-by-default purge Gate, audit hook and Filament
  `ActionCalled` invalidation.

### Correctness

- Cache failures fall back to the database; invalidation failures are logged and surface loudly.
- Reads inside transactions bypass the cache; writes invalidate after commit by default.
- Paired lifecycle writes emit one audit/stats notification per logical chain
  (update, soft delete, restore, force delete) while still bumping the version token.
- `oomycache:doctor` warns about uncacheable declared dependencies; `oomycache:bench` separates
  application queries from cache-store statements and resets memoization between samples.

### Quality

- Pest suite covering the engine, stores, payload security/chunking, tenancy, pivots, raw queries,
  lifecycle dedupe, bridge and commands; PHPStan, Pint and 100% type coverage in CI.
- Real-driver CI lanes for Redis, Memcached, MySQL and PostgreSQL, plus the PHP/Laravel matrix.
- Local EnvKit hardening: multi-process cron/queue/file/store validation, outage fail-open and
  authenticated Filament load tests.

### Known limits

- Raw SQL writes, `saveQuietly()`/`withoutEvents()` and raw pivot-table writes require an explicit
  `Oomycache::flush()` / `flushTables()`.
- `rememberQuery()` entries are invalidated only by the tables the caller lists.
- File-store deployments are per-host and need periodic cleanup of unreachable versioned keys;
  database stores pay cache-table statements on warm reads.
- A stable release does not remove the need to benchmark the deployment host and cache store.
