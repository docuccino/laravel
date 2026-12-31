<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\ClosedLists;

use Docuccino\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\QueryBuilder\Filters\Filter;

/** @implements Filter<Model> */
#[QueryParameter(enum: ['light', 'heavy'])]
final class WeightFilter implements Filter
{
    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $query->whereRaw($value === 'light' ? 'weight < 5' : 'weight >= 5');
    }
}
