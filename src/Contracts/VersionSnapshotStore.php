<?php

declare(strict_types=1);

namespace Oomycache\Oomycache\Contracts;

/**
 * Optional capability on top of VersionStore: read the global token and any
 * number of table tokens in a single store round-trip.
 *
 * Implemented by the bundled CacheVersionStore. It is a separate interface so a
 * custom VersionStore keeps working unchanged; the engine then falls back to
 * one read per token.
 */
interface VersionSnapshotStore
{
    /**
     * Resolve the global token plus one token per table, creating any missing
     * token exactly as get()/global() would.
     *
     * The global token is always part of the result, so a caller that needs
     * both never has to make a second call.
     *
     * @param  list<string>  $tables
     * @return array{global: string, tables: array<string, string>}
     */
    public function snapshot(array $tables, ?string $connection = null): array;
}
