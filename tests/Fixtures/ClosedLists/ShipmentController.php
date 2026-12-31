<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\ClosedLists;

use Docuccino\Attributes\BodyParameter;
use Docuccino\Attributes\CookieParameter;
use Docuccino\Attributes\HeaderParameter;
use Docuccino\Attributes\PathParameter;
use Docuccino\Attributes\QueryParameter;
use Docuccino\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Models\Gadget;

final class ShipmentController
{
    #[PathParameter('carrier', enum: ['dhl', 'ups'])]
    #[QueryParameter('sort', description: 'The order of the list.', enum: ['-created_at', 'created_at'])]
    #[QueryParameter('states', type: 'list<string>', enum: ['draft', 'sent'])]
    #[QueryParameter('loose', type: '?array', enum: ['a'])]
    #[QueryParameter('mixed', type: 'array|string', enum: ['a'])]
    #[HeaderParameter('X-Mode', enum: ['live', 'test'])]
    #[CookieParameter('size', enum: [10, 20])]
    #[BodyParameter('state', enum: ['draft', 'sent'])]
    #[Response(type: ShipmentData::class)]
    public function store(string $carrier): JsonResponse
    {
        return response()->json(new ShipmentData);
    }

    /** @return LengthAwarePaginator<int, Gadget> */
    #[QueryParameter('sort', enum: ['name', '-name'])]
    #[QueryParameter('include', enum: ['parts'])]
    public function sorted(): LengthAwarePaginator
    {
        return QueryBuilder::for(Gadget::class)
            ->allowedSorts(['name', 'price'])
            ->allowedIncludes(['parts', 'owner'])
            ->paginate();
    }

    /** @return LengthAwarePaginator<int, Gadget> */
    public function index(): LengthAwarePaginator
    {
        return QueryBuilder::for(Gadget::class)
            ->allowedFilters([AllowedFilter::custom('weight', new WeightFilter)])
            ->paginate();
    }
}
