<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\QueryBuilder;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Models\Gadget;

/** One filter name registered twice, in every way an action can. */
final class RepeatedFilterController
{
    /**
     * @return LengthAwarePaginator<int, Gadget>
     */
    public function branches(Request $request): LengthAwarePaginator
    {
        if ($request->boolean('archive')) {
            return QueryBuilder::for(Gadget::class)->allowedFilters([AllowedFilter::trashed('state')])->paginate(20);
        }

        return QueryBuilder::for(Gadget::class)->allowedFilters([AllowedFilter::partial('state')])->paginate(20);
    }

    /**
     * The second call replaces the list of the first.
     *
     * @return LengthAwarePaginator<int, Gadget>
     */
    public function replaced(): LengthAwarePaginator
    {
        return QueryBuilder::for(Gadget::class)
            ->allowedFilters([AllowedFilter::trashed('state')])
            ->allowedFilters([AllowedFilter::partial('state')])
            ->paginate(20);
    }

    /**
     * As above, where the calls are statements and could as well stand in branches.
     *
     * @return LengthAwarePaginator<int, Gadget>
     */
    public function inTurn(): LengthAwarePaginator
    {
        $query = QueryBuilder::for(Gadget::class);
        $query->allowedFilters([AllowedFilter::trashed('state')]);
        $query->allowedFilters([AllowedFilter::partial('state')]);

        return $query->paginate(20);
    }

    /**
     * @return LengthAwarePaginator<int, Gadget>
     */
    public function together(): LengthAwarePaginator
    {
        return QueryBuilder::for(Gadget::class)
            ->allowedFilters([AllowedFilter::trashed('state'), AllowedFilter::partial('state')])
            ->paginate(20);
    }

    /**
     * @return LengthAwarePaginator<int, Gadget>
     */
    public function exactFirst(): LengthAwarePaginator
    {
        return QueryBuilder::for(Gadget::class)
            ->allowedFilters([AllowedFilter::exact('state', 'status')->default('draft'), AllowedFilter::partial('state', 'status')])
            ->paginate(20);
    }

    /**
     * @return LengthAwarePaginator<int, Gadget>
     */
    public function exactLast(): LengthAwarePaginator
    {
        return QueryBuilder::for(Gadget::class)
            ->allowedFilters([AllowedFilter::partial('state', 'status'), AllowedFilter::exact('state', 'status')->default('draft')])
            ->paginate(20);
    }
}
