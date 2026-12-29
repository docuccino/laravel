<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports;

use Docuccino\Attributes\QueryParameter;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Casts\Date;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * Takes a date, in a file that imports the enum `Date`.
 *
 * @implements Filter<Model>
 */
#[QueryParameter(type: 'date')]
final class ImportingFilter implements Filter
{
    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $query->where($property, $value);
    }
}
