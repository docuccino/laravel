<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Pagination;

use Illuminate\Pagination\LengthAwarePaginator;

/**
 * An application's paginator that changes how pages are linked, and is sent by the framework's own methods.
 *
 * @template TKey of array-key
 * @template TValue
 *
 * @extends LengthAwarePaginator<TKey, TValue>
 */
final class ArticlePaginator extends LengthAwarePaginator
{
    public $onEachSide = 1;
}
