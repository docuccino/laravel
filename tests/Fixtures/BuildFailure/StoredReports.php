<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BuildFailure;

use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Models\Gadget;

/** A service that holds one. */
final class StoredReports
{
    /** @var QueryBuilder<Gadget> */
    public readonly QueryBuilder $query;

    public function __construct(public ?RedisStore $store = null)
    {
        $this->query = QueryBuilder::for(Gadget::class)->allowedFilters('name');
    }

    public function store(): RedisStore
    {
        return $this->store ??= new RedisStore;
    }
}
