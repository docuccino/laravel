<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\QueryBuilder;

use Docuccino\Attributes\IgnoreParam;
use Docuccino\Attributes\QueryParameter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Filters\CompositeFilter;
use Workbench\App\Models\Gadget;

/** Allow-lists of names that are all digits, which PHP turns into integers wherever one is an array key. */
final class NumericNamesController
{
    /**
     * @return LengthAwarePaginator<int, Gadget>
     */
    #[QueryParameter('fields[1]', example: ['z'])]
    #[IgnoreParam('filter[2]')]
    public function index(): LengthAwarePaginator
    {
        return QueryBuilder::for(Gadget::class)
            ->allowedFilters([AllowedFilter::custom('0', new CompositeFilter), '1', '2'])
            ->allowedSorts(['0', '1'])
            ->allowedIncludes(['0', '1'])
            ->allowedFields(['0.y', '1.z', '1.-z', '1.z-', '3'])
            ->paginate(20);
    }
}
