<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Pagination;

use Illuminate\Pagination\LengthAwarePaginator;

/**
 * An application's paginator sending a page of its own.
 *
 * @template TKey of array-key
 * @template TValue
 *
 * @extends LengthAwarePaginator<TKey, TValue>
 */
final class CompactPaginator extends LengthAwarePaginator
{
    public function toArray(): array
    {
        return ['rows' => $this->items->toArray(), 'more' => $this->hasMorePages()];
    }
}
