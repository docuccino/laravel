<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\QueryBuilder;

/** A query class nothing declares to hold a builder: its one typed property is a class that is none, yet. */
final class UntypedGadgetList
{
    /** @var mixed */
    private $query;

    public function __construct(private readonly LooseGadgetQuery $loose)
    {
        $this->query = $loose;
    }

    public function query(): mixed
    {
        return $this->query ?? $this->loose;
    }
}
