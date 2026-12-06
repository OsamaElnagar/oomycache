<?php

declare(strict_types=1);

namespace Oomycache\Oomycache\Cache;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository;
use Oomycache\Oomycache\Contracts\VersionSnapshotStore;
use Oomycache\Oomycache\Contracts\VersionStore as VersionStoreContract;

/**
 * Version tokens live in the shared cache store under forever keys, so
 * invalidation is a single O(1) write on every driver (no tags, no scans).
 */
final class CacheVersionStore implements VersionSnapshotStore, VersionStoreContract
{
    public function __construct(
        private readonly CacheManager $cache,
        private readonly Repository $config,
    ) {}

    public function get(string $table, ?string $connection = null): string
    {
        $key = $this->tableKey($table, $connection);

        return $this->readMany([$key])[$key];
    }

    public function bump(string $table, ?string $connection = null): string
    {
        $token = $this->newToken();
        $this->repository()->forever($this->tableKey($table, $connection), $token);

        return $token;
    }

    public function global(): string
    {
        $key = $this->globalKey();

        return $this->readMany([$key])[$key];
    }

    /**
     * @param  list<string>  $tables
     * @return array{global: string, tables: array<string, string>}
     */
    public function snapshot(array $tables, ?string $connection = null): array
    {
        $globalKey = $this->globalKey();
        $tableKeys = [];

        foreach (array_unique($tables) as $table) {
            $tableKeys[$table] = $this->tableKey($table, $connection);
        }

        $values = $this->readMany([$globalKey, ...array_values($tableKeys)]);
        $tokens = [];

        foreach ($tableKeys as $table => $key) {
            $tokens[$table] = $values[$key];
        }

        return ['global' => $values[$globalKey], 'tables' => $tokens];
    }

    public function bumpGlobal(): string
    {
        $token = $this->newToken();
        $this->repository()->forever($this->globalKey(), $token);

        return $token;
    }

    /**
     * One getMultiple() for every key, then a forever() only for the tokens that
     * do not exist yet.
     *
     * On the database store each single get() is its own SELECT, so reading the
     * global token and a table token one at a time cost two cache-table
     * statements per first warm read; the batched read is one.
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private function readMany(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $repository = $this->repository();
        $values = [];

        foreach ($repository->getMultiple($keys) as $key => $value) {
            $values[(string) $key] = $value;
        }

        $resolved = [];

        foreach ($keys as $key) {
            $token = $values[$key] ?? null;

            if (! is_string($token) || $token === '') {
                $token = $this->newToken();
                $repository->forever($key, $token);
            }

            $resolved[$key] = $token;
        }

        return $resolved;
    }

    private function tableKey(string $table, ?string $connection): string
    {
        return $this->prefix().':version:'.hash('xxh128', ($connection ?? 'default').'|'.$table);
    }

    private function globalKey(): string
    {
        return $this->prefix().':version:global';
    }

    private function prefix(): string
    {
        return (string) $this->config->get('oomycache.prefix', 'oomycache');
    }

    private function repository(): CacheRepository
    {
        return $this->cache->store($this->config->get('oomycache.store'));
    }

    private function newToken(): string
    {
        return 'v'.bin2hex(random_bytes(8));
    }
}
