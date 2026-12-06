<?php

declare(strict_types=1);

namespace Oomycache\Oomycache\Tests\Fixtures;

use Oomycache\Oomycache\Contracts\VersionStore;

/**
 * Custom VersionStore that deliberately does NOT implement
 * VersionSnapshotStore, so the engine has to use its per-token fallback.
 *
 * Tokens are stable per table, which is what a real custom store does between
 * writes: the same key must come out of every request.
 */
final class RecordingVersionStore implements VersionStore
{
    /**
     * Every table token read, as "connection|table".
     *
     * @var list<string>
     */
    public array $tableReads = [];

    public int $globalReads = 0;

    public function get(string $table, ?string $connection = null): string
    {
        $this->tableReads[] = ($connection ?? 'default').'|'.$table;

        return 'v-'.$table;
    }

    public function bump(string $table, ?string $connection = null): string
    {
        return 'v-'.$table;
    }

    public function global(): string
    {
        $this->globalReads++;

        return 'v-global';
    }

    public function bumpGlobal(): string
    {
        return 'v-global';
    }
}
