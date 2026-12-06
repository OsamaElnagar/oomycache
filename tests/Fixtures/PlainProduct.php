<?php

declare(strict_types=1);

namespace Oomycache\Oomycache\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * Same table as the cacheable Product, but without HasQueryCache.
 *
 * Writes to this model must not bump a version token: nothing about it is
 * cached, so there is no entry that could go stale.
 */
final class PlainProduct extends Model
{
    protected $table = 'products';

    protected $guarded = [];
}
