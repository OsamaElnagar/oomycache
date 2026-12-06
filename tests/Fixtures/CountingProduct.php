<?php

declare(strict_types=1);

namespace Oomycache\Oomycache\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Oomycache\Oomycache\Concerns\HasQueryCache;

/**
 * Model that counts the two framework calls the read path used to repeat.
 */
final class CountingProduct extends Model
{
    use HasQueryCache;

    public static int $constructions = 0;

    public static int $tableCalls = 0;

    protected $table = 'products';

    protected $guarded = [];

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(array $attributes = [])
    {
        self::$constructions++;

        parent::__construct($attributes);
    }

    public function getTable(): string
    {
        self::$tableCalls++;

        return parent::getTable();
    }
}
