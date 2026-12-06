# OoMyCache Configuration Reference

> **Source of truth:** `packages/OoMyCache/config/oomycache.php`. The package publishes it with
> `php artisan vendor:publish --tag=oomycache-config`. `php artisan oomycache:doctor` validates the
> values that would otherwise fail silently and exits non-zero on bad configuration.
>
> **v0.1.0-alpha.1 scope:** the keys below are the ones the code actually reads. Removed/roadmap keys
> (tags strategy, locking, debug/log-channel, serialized-model allow-list, relation-depth cap) were
> deleted rather than advertised-but-ignored; see §4.

## 1. Core keys

| Key | Default | Read by | Notes |
| --- | --- | --- | --- |
| `enabled` | `true` | engine | master switch; disables reads + invalidation listeners |
| `store` | `null` | engine/stats | `null` = Laravel default cache store, or a store name |
| `prefix` | `oomycache` | key builder/version store | use a unique prefix per app on shared stores |
| `version` | `1` | key builder | bump when the cached payload/model shape changes |
| `ttl` | `300` | engine | default entry lifetime (seconds); validated `>= 1` |
| `ttl_jitter` | `0.10` | engine | random fraction removed from TTL; validated `0–0.5` |
| `cache.reads` | `true` | engine options | cache `get`/`first`/aggregates etc. |
| `cache.aggregates` | `true` | engine options | `count`/`sum`/`avg`/`min`/`max`/`exists` |
| `cache.pagination` | `true` | engine options | `paginate`/`simplePaginate` item queries |
| `cache.single_records` | `true` | engine options | `find`/route-binding-shaped single reads |
| `cache.value_and_pluck` | `true` | engine options | `value`/`pluck` |
| `cache.negative` | `false` | engine options | cache empty/null results; off by default. When false, empty results are re-queried every time and counted as `empty_bypasses` in stats. `rememberQuery()` also accepts a per-call `negativeTtl` argument to cache one raw empty result. |
| `cache.negative_ttl` | `10` | engine options | TTL for negative entries; also a model/preset option (refreshed by `forgetOptions()`). Per-call `cacheNegativeFor()` / `cacheFor(..., negativeTtl: ...)` overrides it for one query and makes zero/bool aggregate results negative-eligible |
| `cache.invalidation_dedupe_ms` | `100` | engine | window for deduping builder-write + model-event notifications in one logical write chain; raise for slow hooks/listeners, `0` disables the time window (lifecycle reasons still dedupe) |
| `cache.search_terms` | `false` | engine | cache user-search-shaped queries (unsafe-ish; keep off) |
| `cache.skip_query_patterns` | `[]` | engine | raw SQL substrings never cached |
| `cache.skip_models` | `[]` | engine | model classes never cached even with the trait |
| `cache.pivot_invalidation` | `true` | engine (belongsToMany relation) | flush both sides after attach/detach/sync/toggle/pivot updates |

## 2. Safety & payload

| Key | Default | Notes |
| --- | --- | --- |
| `safety.skip_reads_in_transactions` | `true` | reads inside a transaction bypass the cache |
| `safety.invalidate_after_commit` | `true` | writes inside a transaction flush after commit |
| `safety.intercept_mass_writes` | `true` | builder `update/delete/insert/upsert/increment/...` flush namespaces |
| `safety.skip_in_console` | `false` | bypass caching for artisan/console reads |
| `safety.fail_silently` | `true` | report **cache read/write** errors instead of throwing; it never changes invalidation behavior |
| `safety.log_invalidation_failures` | `true` | log critical on failed version bumps before the (default) rethrow |
| `safety.throw_on_invalidation_failure` | `true` | dedicated opt-out for loud invalidation: when `false`, failed version bumps in model flush paths are logged and swallowed. Stale entries during a store outage are the accepted trade-off |
| `safety.max_payload_bytes` | `1048576` | single-key size cap when chunking is disabled |
| `payload.mode` | `arrays` | **only `arrays` is implemented**; doctor fails otherwise |
| `payload.memoize_per_request` | `true` | reuse decoded payloads within one request (purged on writes) |
| `payload.compression.enabled` | `false` | gzip/deflate/zstd envelope above `threshold_bytes` |
| `payload.compression.threshold_bytes` | `65536` | compress payloads at/above this stored size |
| `payload.compression.algorithm` | `gzip` | `gzip`, `deflate`, `zstd` (doctor validates) |
| `payload.compression.max_bytes` | `2097152` | decompression bomb cap; `0` disables |
| `payload.chunking.enabled` | `true` | split large payloads behind a manifest |
| `payload.chunking.chunk_bytes` | `262144` | chunk size; must be `>= 1` |
| `payload.chunking.max_chunks` | `64` | chunk count guard; bypass above it |
| `payload.chunking.max_total_bytes` | `2097152` | hard reconstructed-payload cap; `0` disables |

## 3. Tenancy, observability, maintenance

| Key | Default | Notes |
| --- | --- | --- |
| `tenant.resolver` | `null` | class implementing `Contracts\TenantResolver`; validated by doctor |
| `tenant.include_user` | `false` | bridge resolver adds a hashed user segment |
| `events.enabled` / `events.hits` / `events.misses` / `events.invalidations` | `true` | event emission switches; invalidation/clear events are also suppressed while the package is disabled |
| `stats.enabled` | `false` | cache-backed hit/miss/bypass/invalidation/clear counters; `empty_bypasses` tracks empty results skipped because negative caching is off. Counters use atomic `increment()`; `window_seconds` is the real age of the window and `CacheStats::reset()` starts a new one |
| `stats.store` | `null` | store for counters (defaults to `oomycache.store`, then Laravel's default cache store) |
| `stats.ttl` | `3600` | counter window |
| `stats.sample_rate` | `1.0` | `(0, 1]` sampling; validated |
| `commands.register` | `true` | auto-register `status/clear/doctor/bench/prune` |
| `maintenance.prune.chunk` | `100` | rows per keyset page |
| `maintenance.prune.max_seconds` | `5.0` | soft budget (`0` disables) |
| `maintenance.prune.sleep_us` | `0` | micro-pause between pages |
| `presets.*` | built-in presets | named option bundles used by `model_presets` |
| `model_presets` | `[]` | model class → preset name; unknown names fail doctor |
| `filament.dashboard.can_view` | `null` | optional Gate for the companion studio page |
| `filament.dashboard.can_purge` | `null` | **required** Gate for destructive studio actions (deny-by-default) |
| `filament.dashboard.navigation_label` | `Query Cache` | studio navigation label |
| `filament.dashboard.navigation_group` | `null` | studio navigation group; `null` inherits the panel default |
| `filament.dashboard.navigation_sort` | `null` | studio navigation sort; lower values move it higher |
| `filament.dashboard.navigation_badge` | `off` | bridge studio badge source: `hit-rate` / `invalidations` / `models` / `off`; core only publishes the key |
| `filament.dashboard.studio_page` | `null` | optional `QueryCacheStudio` subclass registered by the bridge; invalid values fall back to the packaged page |
| `filament.invalidation.flush_all_bulk_actions` | `true` (env `OOMYCACHE_FILAMENT_FLUSH_ALL_BULK_ACTIONS`) | bridge flushes after every Filament bulk action (safest); set `false` to limit flushes to known write action names and call `FilamentCacheInvalidator::flushForAction()` for custom bulk writers |

## 4. Removed in alpha (were advertised but unimplemented)

| Removed key | Why |
| --- | --- |
| `invalidation` / tag strategy | invalidation is always version-token based; tags never used |
| `locking` (stampede protection) | not implemented; no single-flight |
| `debug`, `log_channel` | no debug logging pipeline |
| `safety.redact_bindings_in_logs` | bindings are never logged (keys contain hashes only) |
| `safety.max_relation_depth` | not enforced; codecs store relations as delivered |
| `safety.allow_serialized_models` | arrays-JSON only; no serialized model mode |
| `payload.mode=models` | no models codec; `payload.mode` now only accepts `arrays` |
| `tenant.include`, `tenant.user_resolver` | segment composition is resolver-driven; bridge uses `include_user` |
| `filament.enabled/tenant_keys/panel_keys/flush_after_*` | bridge is opt-in per panel via the plugin; dashboard nav keys are now read (see §3) |

## 5. Runtime memoization (and how to invalidate it)

The read path memoizes work that cannot change within a request. Every memo below is dropped by
`QueryCacheEngine::resetRuntimeState()`, which the service provider already binds to
`Illuminate\Queue\Events\JobProcessing` and Octane's `RequestReceived`/`RequestTerminated` events. In a
classic PHP-FPM process the engine singleton dies with the request, so no action is needed.

| Memoized | Source | Dropped by | Why it is safe |
| --- | --- | --- | --- |
| Per-model resolved options | `oomycache.*` + `model_presets` + `queryCacheOptions()` | `forgetOptions()`, `resetRuntimeState()` | config is read per class, not per query |
| `isCacheableModel()` result | trait/contract graph + `cache.skip_models` | `forgetOptions()`, `resetRuntimeState()` | trait usage is compile-time; `skip_models` is the only runtime input |
| `TenantResolver` instance | `tenant.resolver` binding | `resetRuntimeState()` | `resolve()` is still called per query, so panel/tenant switches keep working |
| Global + table version tokens | version store, read together through one `getMultiple()` (`Contracts\VersionSnapshotStore::snapshot()`) | `resetRuntimeState()`, `flushTable()` (table token), `clear()` (global token) | a token bump during the request also clears the request payload memo |
| Decoded payloads | `payload.memoize_per_request` | `resetRuntimeState()`, any `flushTable()` | purged on every write, so a read-after-write in one request sees fresh data |
| Model payload prototypes | payload codec | end of `decode()` | per-decode scope only; one instance per model class, exactly like `Builder::hydrate()` |
| Resolved cache repository | `store` (or `cache.default`) | `resetRuntimeState()` | a worker that changes the configured store mid-process cannot keep using the previous one |

The invalidation listeners are **not** a per-request memo: they are concrete per-class
`eloquent.saved|deleted|restored|forceDeleted` listeners registered once per process when a model
boots. `resetRuntimeState()` deliberately leaves them in place, and a new app instance in the same
process (Testbench, a swapped dispatcher, Octane reload) re-wires the classes it has seen.

Consequences for operators:

- Changing `oomycache.cache.skip_models` at runtime takes effect after `forgetOptions()` (or
  `forgetOptions(SomeModel::class)` for a single class). Changing `ttl`, `ttl_jitter`,
  `cache.*`, `negative*`, `dependencies` and preset options likewise takes effect after
  `forgetOptions()`.
- Re-binding `Contracts\TenantResolver` after the engine has already resolved a query needs
  `resetRuntimeState()` to be observed; mutating the bound resolver's own state does not.
- `enabled`, `events.*`, `safety.*`, `stats.*` and `prefix`/`version` are read fresh on every use and
  need no invalidation.

## 6. Validation rules enforced by `oomycache:doctor`

`payload.mode != arrays`, `ttl < 1`, `ttl_jitter` outside `0–0.5`, invalid compression algorithm,
negative compression/chunk caps, `chunk_bytes/max_chunks < 1`, `stats.sample_rate` outside `(0,1]`,
missing/invalid `tenant.resolver`, and unknown `model_presets` names fail the command with exit code 1.
Warnings (disabled package) do not fail it. Doctor also warns when a cacheable model's `dependencies`
entry points at a model without `HasQueryCache`: that dependency cannot invalidate the cached model
automatically, so add the trait or flush explicitly.
