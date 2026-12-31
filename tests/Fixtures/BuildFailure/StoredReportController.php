<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BuildFailure;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Models\Gadget;

/** Actions that touch a class which cannot be loaded, each its own way. Only ever reflected. */
final class StoredReportController extends Controller
{
    public function built(): JsonResponse
    {
        $store = new RedisStore;

        return new JsonResponse(QueryBuilder::for(Gadget::class)->allowedSorts('name')->paginate());
    }

    public function held(StoredReports $reports): JsonResponse
    {
        return new JsonResponse($reports->query->allowedSorts('name')->paginate());
    }

    public function returned(StoredReports $reports): JsonResponse
    {
        return new JsonResponse($reports->store()->get('daily'));
    }
}
