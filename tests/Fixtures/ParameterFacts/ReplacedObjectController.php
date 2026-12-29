<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\ParameterFacts;

use Docuccino\Attributes\IgnoreParam;
use Docuccino\Attributes\QueryParameter;

/** A member of `filter`, and then a `filter` declared whole, which has no such member. */
final class ReplacedObjectController
{
    #[QueryParameter('filter[status]', required: false)]
    #[QueryParameter('filter[kept]', required: true)]
    #[QueryParameter('filter', type: 'array{x: int, y?: int}')]
    #[QueryParameter('filter[status]', required: true)]
    public function thenObject(): array
    {
        return [];
    }

    #[QueryParameter('filter[status]', required: true)]
    #[QueryParameter('filter', type: 'array{x: int, y?: int}')]
    public function thenObjectAlone(): array
    {
        return [];
    }

    #[QueryParameter('filter[status]', required: true)]
    #[QueryParameter('filter', type: 'string')]
    public function thenString(): array
    {
        return [];
    }

    #[QueryParameter('filter[status]', required: true)]
    #[QueryParameter('filter', type: 'int|string')]
    #[IgnoreParam('filter[nope]')]
    public function thenUnion(): array
    {
        return [];
    }
}
