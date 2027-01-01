<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Eloquent;

use Illuminate\Database\Eloquent\Model;

/** A model with a column named by a number, which PHP keeps as one wherever a name is a key. Only ever reflected. */
final class YearlyTotal extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['region', '2024'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['region' => 'string'];
    }
}
