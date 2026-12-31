<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\QueryBuilder;

use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Models\Gadget;

/** One of those, which hands its parent the builder. */
final class NamedGadgets extends HeldGadgets
{
    public function __construct()
    {
        parent::__construct(QueryBuilder::for(Gadget::class)->allowedFilters('name'));
    }
}
