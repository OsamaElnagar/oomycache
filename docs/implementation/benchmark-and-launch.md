# OoMyCache — Benchmark & Launch Readiness

> **Date:** 2026-11-09 · **Environment:** EnvKit site `filament-custom-pages` · PHP 8.5.12 · Laravel 13.40 ·
> Filament 5.11.2 · Livewire 4.4.8 · SQLite (dogfood) / database cache store · seeded ERP dataset
> (3k products, 2.5k purchase orders, 7k lines, 6k stock levels, 5k invoices, 200 suppliers).

This document is the launch-readiness snapshot: what has been proven, the measured performance,
payload/ops characteristics, honest gaps, and the recommended alpha → beta → stable sequence.

## 1. Executive summary

OoMyCache is feature-complete for the core promise — transparent Eloquent query caching with
O(1) table-keyed invalidation — and has been dogfooded in a real Filament ERP app with:

| Area | Evidence |
| --- | --- |
| Core package | **73 passed + 1 skipped driver lane / 261 assertions**, PHPStan level 7 clean, Pint clean, **100% type coverage** |
| Filament companion (`osamaelnagar/oomycache-filament`) | **6 tests / 9 assertions**, PHPStan/Pint clean, own GitHub Actions matrix (PHP 8.3–8.5 × Laravel 12/13 × Testbench 10/11) |
| Dogfood app suite | **162 tests / 580 assertions** (Filament resources/widgets/pages, relation managers, Livewire front office, Redis, tenancy) |
| Live cache behaviour | Warm reads: **0 application queries** on Filament pages, relation-manager E2E, and plain Livewire pages (database store still executes cache-table statements; see `store_queries` in bench JSON) |
| Real Redis | phpredis installed through EnvKit; cache-store test passes against Redis 8.8 |
| Tenancy | real tenant-enabled panel: A/B isolation, back-to-A hits, fail-closed `tenant-unresolved` |
| Payload hardening | compression envelope, per-request memo, negative caching with short TTL |
| Maintenance | `oomycache:prune` with expiry-guarded keyset deletes; live run removed 122 expired rows |

**Verdict:** ready for a public **alpha** after the remaining release chores (Packagist metadata/release,
chunking, a final hook/Octane pass). The product's core differentiator — correct O(1) invalidation under
Filament's pagination, eager loads, widgets and pivot actions — is proven end-to-end.

## 2. Benchmarks

Method: `php artisan oomycache:bench {model} --limit=50 --samples=3 --json`, run on the seeded app with
its normal database cache store (`CACHE_STORE=database`). The command clears the cache, measures one
cold run (includes the database query + cache-table write), then 3 warm runs. `app_queries` excludes
cache-store bookkeeping queries (`cache` / `cache_locks` tables); `queries` includes them.

| Model | Cold (total / app queries) | Cold time | Warm avg (total / app queries) | Warm time | Saved per warm read |
| --- | --- | --- | --- | --- | --- |
| `App\Models\Product` | 7 / 1 | 22.8 ms | 2 / **0** | **7.7 ms** | 1 app query, 66% latency |
| `App\Models\Supplier` | 7 / 1 | 20.3 ms | 2 / **0** | **5.4 ms** | 1 app query, 73% latency |
| `App\Models\PurchaseOrder` | 7 / 1 | 24.0 ms | 2 / **0** | **7.6 ms** | 1 app query, 68% latency |

Raw Product output:

```json
{"model":"App\\Models\\Product","limit":50,
 "cold":{"queries":7,"app_queries":1,"ms":22.818},
 "warm_avg_ms":7.675,"warm_avg_app_queries":0,
 "warm":[{"queries":2,"app_queries":0,"ms":7.809},
         {"queries":2,"app_queries":0,"ms":7.301},
         {"queries":2,"app_queries":0,"ms":7.914}]}
```

Notes:
- Timings vary with OS cache/opcache; an earlier run measured Product cold 41.4 ms / warm 20.3 ms on a
  cold PHP opcache. The invariant that matters is **0 application queries** for warm reads.
- On the database store, the **first** warm read of a request costs **2** cache-table queries
  (`tests/Bench/StoreStatementsProbeTest.php`): one multi-key read for the global and table version
  tokens together, and one for the payload. It was 3 until the two token reads were batched behind
  `VersionSnapshotStore::snapshot()`. Both tokens are memoized for the rest of the process, so a second
  read of the same key in the same request costs 0 statements and a read of another key costs 1
  (payload only). Redis/file stores remove this overhead; use Redis in production for the best latency.
- The live Filament page is heavier than raw model queries: `/admin/products` renders ~508 KB HTML in
  ≈0.50–0.70 s warm vs ≈0.77 s cold (EnvKit; dumps capture varies ±0.15 s). The automated
  `test('ProductResource warm page', …)` asserts **0 ERP-table queries** for that render.

## 3. Payload, memory and ops

Measured on the live SQLite cache table after a prune (read-only SQL):

| Metric | Value |
| --- | --- |
| Cache rows | 23 (14 are `:version:` tokens; the rest are warm payloads) |
| Payload+key bytes | ≈118 KB total (≈5 KB average payload) |
| `cache_locks` rows | 0 |
| Payload format | JSON string (`OOMYCACHE1:`) — safe under `cache.serializable_classes = false` |
| Optional compression | gzip/deflate/zstd envelope above threshold (default off, 64 KB threshold) |
| Negative caching | off by default; when enabled, empty results are cached for `negative_ttl` (10 s) |

Ops expectations:
- **Invalidation is a version-token bump** — no key scans, no tag dependency, no `Cache::flush()`.
- **Database store needs pruning**; schedule `Schedule::command('oomycache:prune')->hourly()->withoutOverlapping();`
  (live dry-run: scanned 136, expired 122; real run deleted 122 in 469 ms).
- **Redis**: native TTL; prune refuses it with a hint. Prefer Redis for production.
- **Driver matrix locally**: array/file/database covered by `tests/Feature/CacheStoreMatrixTest.php`; a real
  EnvKit smoke test wrote and read Laravel's database cache store on **MySQL 13** and **PostgreSQL 18**
  (both `OK`); the real phpredis test runs in the dogfood app.
- **File store**: prune refuses (recommends `vectorial1024/laravel-cache-evict`); TTL expiry is Laravel's job.
- **Long workers/Octane**: `QueryCacheEngine::forgetOptions()` re-reads config; version tokens are
  re-resolved per request/query when changed elsewhere.

## 3a. Hot-path measurement (2026-12-04)

Package-level measurement of the code path behind every cached read. This is a *different* measurement
from §2: no application, no network, SQLite in-memory, array cache store, so it isolates the package's
own CPU cost instead of end-to-end latency.

Environment: PHP 8.5.13 (CLI, `opcache.enable_cli=0`, JIT off), Laravel 13.40.0, SQLite `:memory:`,
array cache store. Host: this workstation (x86-64 Linux).

Reproduce:

```bash
cd packages/OoMyCache
vendor/bin/pest tests/Bench        # writes build/bench/*.json (ignored by git)
vendor/bin/pest tests/Bench/StoreMatrixProbeTest.php   # build/bench/store-{array,file,database}.json
vendor/bin/pest tests/Bench/EventTaxProbeTest.php      # build/bench/event-tax.json
```

`tests/Bench` is deliberately outside the `phpunit.xml.dist` test suites, so `composer test` stays fast;
run it explicitly. No sampling profiler (xdebug, excimer, spx, perf) is installed on this host, so every
figure below comes from targeted `hrtime()` instrumentation; per-phase probes are in `tests/Bench`.

### Before/after (same harness, same PHP flags, same machine)

| Operation | Before | After | Δ | How it is proven |
| --- | --- | --- | --- | --- |
| `isCacheableModel()` | 5,735 ns | **73 ns** | −98.7% | memo; `class_uses_recursive()` costs 3,434 ns |
| `QueryContext::capture()` | 49,108 ns | **39,401 ns** | −19.8% | 2 → 1 `getTable()`, 2 → 1 `getConnection()` |
| Payload decode, 50 models / 12.5 KB | 2,219,964 ns | **1,535,794 ns** | −30.8% | 10 → 6 model constructions for 5 rows |
| 50-row cache hit, fresh request | 2,615,749 ns | **1,941,743 ns** | −25.8% | end to end through `->get()` |
| Repeat identical query in one request | 199,992 ns | **140,856 ns** | −29.6% | request memo path |
| Cache miss (50 rows) | 1,940,002 ns | 1,843,724 ns | −5.0% | end to end |
| Bypassed read (`withoutQueryCache()`) | 1,483,323 ns | 1,388,790 ns | −6.4% | 2 → 1 SQL compilation |
| `flushTable()` | 29,253 ns | 23,108 ns | −21.0% | single config-array lookup |
| `flushModelAfterWrite()` | 34,130 ns | 30,128 ns | −11.7% | idem |
| `dontCache()->get()` (control, code unchanged) | 1,354,454 ns | 1,432,064 ns | +5.7% | run-to-run drift |

The control row moved +5.7% between the two runs, so treat single-digit deltas as noise. Normalised
against that control, a bypassed read carried **+128,869 ns** of package overhead before the change and
carries **−43,274 ns** (i.e. no measurable overhead) after it.

Single-process A/B of the payload hydrate strategy (`tests/Bench/DecodeAbProbeTest.php`) removes the
run-to-run drift: hydrating 50 rows from an already-decoded array costs **1,823,728 ns → 1,222,070 ns
(−33%, −602 µs)**; a full `decode()` of the same payload is 1,363,310 ns, of which `json_decode()` is
127,637 ns.

The bypass row is the one place where the wall-clock table is weaker than the mechanism: the control
moved 12% across three runs of unchanged code, so "bypassed read" and "`dontCache()` control" are
indistinguishable at this resolution (±60 µs on a ~1.3 ms query). The authoritative evidence for that
fix is the deterministic compile count (2 → 1), not the millisecond figure.

### Store cost matrix (measured)

Same harness, opcache on (`-d opcache.enable_cli=1`), one 8 KiB payload, one seeded row, 50-row read
path, `tests/Bench/StoreMatrixProbeTest.php`:

| Store | `version_get` | `version_bump` | payload get (8 KiB hit) | cold cached read, 1 row | statements per first warm read |
| --- | --- | --- | --- | --- | --- |
| array | 9,162 ns | 10,723 ns | 5,642 ns | **289,128 ns** | 0 |
| file | 50,731 ns | 58,112 ns | 38,692 ns | **417,155 ns** | 0 |
| database | 99,788 ns | 99,318 ns | 93,257 ns | **657,813 ns** | **2** |

Three things this pins down:

- **The fixed cost of a cold cached read is ~290 µs, plus ~32 µs per hydrated row** (array store). The
  per-row term matches the 50-row hit above: 290 + 50 × 32 ≈ 1,850 µs. Anything that does not reduce the
  fixed term has a ceiling of a few percent on a hit.
- **The database store added ~370 µs per first warm read** when that was three sequential `SELECT`s on
  the cache table (global token, table token, payload) at ~95–100 µs each. The token reads are now one
  `getMultiple()`: an interleaved A/B of the exact operation on a later, heavily loaded run measured
  **681 µs → 429 µs per token-read pair minimum** (median 784 → 525 µs, −33%), and a store-level A/B
  measured two single-key `get()`s at 579 µs vs one two-key `getMultiple()` at 383 µs (minimum). The
  absolute numbers on that run are ~3× the quiet-host row above (one single-key `get()` cost 290 µs vs
  ~95 µs), so read the ratios, not the values.
- **`version_get` is not free even on the array store** (9.2 µs): it does two dotted `config->get()`
  calls (~1.45 µs each) plus a store round-trip and an `xxh128` key hash. It is memoized per request, so
  it is paid once per table per request, not per query.

**Missing from this host:** Redis and Memcached. The `redis-server` binary is present but neither
`ext-redis` nor `predis` is installed, and `composer require --dev predis/predis` fails here on a
platform requirement (`ext-iconv` missing from this PHP build). Obtain the numbers with:

```bash
OOMYCACHE_TEST_DRIVER=redis vendor/bin/pest tests/Bench/StoreMatrixProbeTest.php   # needs ext-redis
```

Redis functional coverage is not missing — `tests/Feature/RealCacheDriverTest.php` has a live lane for
it, gated on `OOMYCACHE_TEST_DRIVER=redis`.

### Deterministic assertions (no wall-clock dependence)

These run inside `composer test` (`tests/Feature/HotPathTest.php`) and assert the *mechanism*, not the
timing:

| Assertion | Before | After |
| --- | --- | --- |
| SQL compilations per bypassed read | 2 | **1** |
| SQL compilations per cacheable read (miss / hit) | 2 / 1 | 2 / 1 |
| `getTable()` lookups per `QueryContext::capture()` | 2 | **1** |
| Cache-table statements per first warm read (database store) | 3 | **2** |
| Model constructions per 5-row payload decode | 10 | **6** |
| Container resolutions of `TenantResolver` per 3 reads | 6 | **1** |
| Listeners resolving `eloquent.retrieved: Model` | 1 (`eloquent.*`) | **0** |
| Concrete write listeners per cacheable model | 4 | 4 |
| Token bumps for a save of a non-cacheable model | 1 | **0** |
| Token bumps for a save of a `cache.skip_models` model | 1 | **0** |

### What is still expensive (measured, not changed)

| Operation | Cost | Where |
| --- | --- | --- |
| `Query::toSql()` — grammar compile for the cache key | **14,080–15,707 ns** | single most expensive op per hit |
| Model hydration (framework) | 11.5–12.1 µs **per model construction** | Laravel 13.40 `Model::__construct` |
| `Model::query()` with the trait vs plain | +4.4 µs (declared `$table`) / +12.6 µs (inferred) | `setModel()` + 2–3 `getTable()` calls |
| `CacheVersionStore::get()` | 9,162 ns (array) / 99,788 ns (database) | memoized per request |
| Database cache store, first warm read | **2 sequential `SELECT`s** | batched token read (`getMultiple()`), payload |
| `CacheStats::record()` | 39,046 ns on / 1,221 ns off, **3 store ops** | `add()`, `add()`, `increment()` |

The token batching is implemented: `CacheVersionStore` reads the global and table version tokens in one
`getMultiple()` (`VersionSnapshotStore::snapshot()`), which is what takes the database store from 3 to 2
cache-table statements per first warm read. What remains is `CacheStats::record()`'s three store
operations on every hit when stats are enabled.

### Event wiring (implemented, with a corrected estimate)

The invalidator used to register one `eloquent.*` wildcard listener, so the dispatcher evaluated a
wildcard for every model event in the application — including the `retrieved` event fired once per
hydrated row. It now registers four concrete listeners (`saved`, `deleted`, `restored`,
`forceDeleted`) per model class, when Eloquent boots that model.

Measured A/B in one process (`tests/Bench/EventTaxProbeTest.php`): dispatching
`eloquent.retrieved: Workbench\App\Models\Product` costs **924.8 ns with the wildcard wiring and
754.3 ns with concrete listeners — 170 ns less per row**, i.e. **8.5 µs per 50-row hydration**
(37.7 µs vs 46.2 µs). The listener count for that event drops from 1 to 0.

This is much smaller than the earlier estimate recorded in this document (`Str::is()` = 736 ns ⇒
≈37 µs per 50 rows). That estimate multiplied a *standalone* `Str::is()` measurement by the event
count; inside the dispatcher the pattern is already compiled and the real delta is 170 ns. The write
path also stopped calling `class_uses_recursive()` per event (**3.4 µs** of a ~31 µs invalidation), and
writes to models that are not cached no longer bump a token at all. Treat the read-side gain as ~0.5%
of a cold hit — it is a structural cleanup (no global listener, no per-event closure allocation), not a
headline number.

## 4. Launch checklist (from plan/05 + plan/06)

| Item | Status | Notes |
| --- | --- | --- |
| Core query engine + Filament paginator COUNT | ✅ done | package tests + dogfood |
| Table-keyed O(1) invalidation | ✅ done | model events, mass writes, afterCommit |
| Relationship/eager-load dependency invalidation | ✅ done | withCount/whereHas/joins/subqueries |
| Arrays-JSON payload/version store commands | ✅ done | `status`, `clear`, `doctor`, `bench`, `prune` |
| Filament bridge + studio page + plugin | ✅ done | companion package, own CI lane |
| Real relation-manager attach/detach E2E | ✅ done | 3 tests, real Filament actions |
| Tenant/panel isolation + fail-closed | ✅ done | real tenant-enabled panel E2E |
| Payload compression + per-request memo + negative caching | ✅ done | package tests |
| Redis driver validation | ✅ done | live phpredis test |
| Prune command | ✅ done | 9 package tests + live run |
| **Chunked payloads** (> ~1 MB) | ✅ done | chunks + manifest, corruption/partial → miss, `max_chunks` guard; 9 tests |
| **Release rehearsal** | ✅ done | temp git split/tag rehearsal passes 23 assertions (1 expected prerelease-pin warning); see [release-rehearsal.md](release-rehearsal.md) |
| **Memcached / MySQL / PostgreSQL / Octane lanes** | 🟡 partial | Local matrix: array/file/database package tests; **real Redis 8.8 + Memcached 1.6.8 app tests pass**; **MySQL 13 + PostgreSQL 18 database-cache smokes green**; driver-matrix CI workflow exists. Octane + Eloquent-on-MySQL/PG package tests pending. |
| **Companion package Packagist release** | ⛔ pending | manifests + tag-triggered release workflows ready ([release-checklist.md](release-checklist.md)); needs repo split + tag + Packagist indexing |
| **Docs site / demo app / install video** | ⛔ pending | README + docs folder are solid; public demo URL missing |
| **Security review (audit of cache-key inputs, tenant leakage)** | ✅ review done + High/L2/L3/L5 fixed | [security-review.md](security-review.md): 3 High, 1 Medium, 3 Low fixed post-review; M2/M4/M5/M6 documented for alpha |
| Benchmark report | ✅ done | this document |

## 5. Recommended launch sequence

### Alpha (internal, this week)
1. Tag `v0.1.0-alpha.1` on `osamaelnagar/oomycache` (core) and `v0.1.0-alpha.1` on
   `osamaelnagar/oomycache-filament`; push both; confirm Packagist auto-update.
2. Run `composer test` in both packages and `php artisan test --compact` in the dogfood app; attach
   output to the release notes.
3. Publish alpha to the Filament Discord / Laravel package channels; ask 5–10 Filament devs to try it.
4. Watch the dogfood app for one week: `oomycache:status` stats (hits/misses/invalidations), prune
   hourly, no stale-read reports.

### Beta (2–4 weeks)
1. Add chunked payloads and the Memcached/MySQL/PostgreSQL/Octane CI lanes.
2. Publish the demo app (the dogfood ERP is already a good candidate) + a short benchmark post with the
   tables from §2.
3. Add a Packagist README badge + docs site page; open GitHub Discussions for support.
4. Address external security review findings; add upgrade notes.

### Stable (after beta feedback)
1. Tag `v1.0.0` for both packages; freeze config keys and document BC guarantees.
2. Publish a launch post (Laravel News / Filament blog / dev.to), include "0 queries on a Filament
   product page" video and the relation-manager invalidation demo.
3. Set up Dependabot + release workflow for both repos; monitor issues for a week before calling it done.

## 6. Risk register

| Risk | Likelihood | Impact | Mitigation |
| --- | --- | --- | --- |
| Stale reads after raw DB writes / pivot writes outside Eloquent | Medium | High | Document; `Oomycache::flush([$model])`; Filament `ActionCalled` bridge; consider DB trigger/outbox later |
| Large payloads exceed cache limits | Medium | Medium | `safety.max_payload_bytes` bypass + dispatch `Bypassed` event; chunking on beta roadmap |
| Multi-tenant leakage | Low | Critical | Tenant/panel segments + fail-closed; real panel E2E; security review before stable |
| Database cache table bloat | Medium | Medium | `oomycache:prune` hourly; monitor rows/bytes |
| Filament/Livewire upgrades break builder assumptions | Medium | High | CI matrix; targeted tests; pinned package compatibility docs |
| Octane long-worker stale config/version memo | Low | Medium | `forgetOptions()`; version tokens stored in cache and memoized per process — audit before Octane lane |
| Adoption friction (Filament panel plugin + trait) | Medium | Medium | One-line trait, one-line plugin; install video; demo repo |

## 7. Reproduction commands

```bash
# core
cd packages/OoMyCache && composer test
vendor/bin/pest tests/Bench            # package-level hot-path harness → build/bench/*.json

# companion bridge
cd packages/OoMyCacheFilament && composer test

# dogfood app
php artisan test --compact
php artisan oomycache:status
php artisan oomycache:bench "App\Models\Product" --limit=50 --samples=3 --json
php artisan oomycache:prune --dry-run

# live URLs (EnvKit)
open https://filament-custom-pages.test/admin/products
open https://filament-custom-pages.test/admin/query-cache
open https://filament-custom-pages.test/erp/products
```

Related: [phase-1-dogfood.md](phase-1-dogfood.md) · [phase-2-progress.md](phase-2-progress.md) ·
[plan/05 QA checklist](../plan/05-qa-checklist.md) · [plan/06 roadmap](../plan/06-roadmap.md) ·
[package README](../../README.md)
