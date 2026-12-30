<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\QueryBuilder;

use Docuccino\Attributes\IgnoreParam;
use Docuccino\Attributes\QueryParameter;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedInclude;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\Enums\FilterOperator;
use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Enums\WidgetStatus;
use Workbench\App\Filters\CompositeFilter;
use Workbench\App\Filters\DocumentedFilter;
use Workbench\App\Http\Requests\FilterWindowRequest;
use Workbench\App\Models\Gadget;

/**
 * Query Builder lists that between them publish every way a filter, a sort, an include and a field is
 * written, with an author's word on some of them above the action and above the class.
 */
#[QueryParameter('filter[status]', description: 'Of the class.', example: ['draft'])]
#[QueryParameter('sort', description: 'Of the class.')]
final class StatedListController
{
    /**
     * @return LengthAwarePaginator<int, Gadget>
     */
    #[QueryParameter('filter[status]', description: 'Of the action.')]
    #[QueryParameter('filter[opaque]', type: 'string')]
    #[QueryParameter('filter[extra]', type: 'integer', required: true)]
    public function filters(Request $request): LengthAwarePaginator
    {
        return QueryBuilder::for(Gadget::class)
            ->allowedFilters([
                'public_id',
                AllowedFilter::exact('status')->default([WidgetStatus::Draft, WidgetStatus::Published]),
                AllowedFilter::exact('state', 'status')->delimiter('|')->default('draft|published'),
                AllowedFilter::exact('maybe', 'status')->nullable(),
                // Only the ones that are on.
                AllowedFilter::exact('on', 'active')->default(false),
                AllowedFilter::exact('beacon.status'),
                AllowedFilter::operator('score', FilterOperator::GREATER_THAN),
                AllowedFilter::scope('min_score')->default(5),
                AllowedFilter::custom('popular', new DocumentedFilter),
                AllowedFilter::custom('opaque', new CompositeFilter),
                AllowedFilter::custom('untyped', new CompositeFilter),
                AllowedFilter::trashed(),
            ])
            ->paginate($request->integer('per_page', 50));
    }

    /**
     * @return LengthAwarePaginator<int, Gadget>
     */
    #[QueryParameter('include', description: 'Of the action.', required: true)]
    public function lists(Request $request): LengthAwarePaginator
    {
        return QueryBuilder::for(Gadget::class)
            ->allowedSorts(['score', AllowedSort::field('begins', 'starts_at')])
            ->defaultSort('-begins', 'score')
            ->allowedIncludes(['beacon', AllowedInclude::count('beaconCount')])
            ->allowedFields(['id', 'score', 'beacons.id'])
            ->paginate($request->integer('limit'));
    }

    /**
     * One entry of each list is the application's own and not to be read, so neither list is all of them.
     *
     * @return LengthAwarePaginator<int, Gadget>
     */
    public function partly(string $more): LengthAwarePaginator
    {
        return QueryBuilder::for(Gadget::class)
            ->allowedFilters(['public_id', AllowedFilter::exact($more)])
            ->allowedSorts(['score', $more])
            ->allowedIncludes(['beacon', $more])
            ->paginate(20);
    }

    /**
     * @return LengthAwarePaginator<int, Gadget>
     */
    #[IgnoreParam(name: 'filter[opaque]', in: 'query')]
    #[IgnoreParam(name: 'filter[status]')]
    #[IgnoreParam(name: 'filter[window][from]', in: 'query')]
    #[IgnoreParam(name: 'sort', in: 'query')]
    public function without(FilterWindowRequest $request): LengthAwarePaginator
    {
        return QueryBuilder::for(Gadget::class)
            ->allowedFilters([
                AllowedFilter::exact('status'),
                AllowedFilter::custom('opaque', new CompositeFilter),
                AllowedFilter::callback('window', static function (Builder $query, mixed $value): void {
                    $query->whereBetween('starts_at', (array) $value);
                }),
            ])
            ->allowedSorts(['score'])
            ->paginate(20);
    }
}
