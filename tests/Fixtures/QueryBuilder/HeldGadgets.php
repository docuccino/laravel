<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\QueryBuilder;

use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Models\Gadget;

/** What query classes share: the builder, which only this one can reach. Only ever reflected. */
abstract class HeldGadgets
{
    /** @param  QueryBuilder<Gadget>  $query */
    public function __construct(private readonly QueryBuilder $query) {}

    public function total(): int
    {
        return $this->query->count();
    }
}
