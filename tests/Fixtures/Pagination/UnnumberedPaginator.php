<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Pagination;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/** An application's paginator sending the framework's page with a list of links of its own. */
final class UnnumberedPaginator extends LengthAwarePaginator
{
    public function linkCollection(): Collection
    {
        return new Collection(['next' => $this->nextPageUrl()]);
    }
}
