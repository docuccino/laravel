<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports;

use Docuccino\Attributes\QueryParameter;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone as Palette;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * Means `Tone` by `Palette`.
 *
 * @implements Filter<Model>
 */
#[QueryParameter(type: 'Palette')]
final class ToneFilter implements Filter
{
    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $query->where($property, $value);
    }
}
