<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\QueryBuilder;

use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Models\Gadget;

/** A query class that holds its builder. Only ever reflected. */
final class GadgetList
{
    /** @var QueryBuilder<Gadget> */
    public readonly QueryBuilder $query;

    public function __construct()
    {
        $this->query = QueryBuilder::for(Gadget::class)->allowedFilters('name');
    }
}
