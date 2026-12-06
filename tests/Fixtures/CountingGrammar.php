<?php

declare(strict_types=1);

namespace Oomycache\Oomycache\Tests\Fixtures;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;

/**
 * Grammar spy that counts how many SELECT statements were compiled.
 *
 * Instrumentation hook for the read path: compiling the statement for the cache
 * key is the single most expensive operation per read, so "how many times did
 * this read compile its SQL" is the direct, deterministic proxy for whether the
 * bypass path skipped context capture.
 */
final class CountingGrammar extends SQLiteGrammar
{
    public static int $selects = 0;

    public function compileSelect(Builder $query)
    {
        self::$selects++;

        return parent::compileSelect($query);
    }
}
