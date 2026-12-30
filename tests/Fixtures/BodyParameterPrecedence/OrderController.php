<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BodyParameterPrecedence;

use Docuccino\Attributes\BodyParameter;
use Illuminate\Http\JsonResponse;

#[BodyParameter('source', type: 'int', description: 'Of the class.', required: true)]
#[BodyParameter('meta.channel', type: 'string', format: 'uuid', description: 'Of the class.', required: true)]
final class OrderController extends ApiController
{
    use ArchivesOrders;

    public function index(): JsonResponse
    {
        return response()->json();
    }

    #[BodyParameter('meta.channel', description: 'Of the action.', required: false)]
    #[BodyParameter('source', type: 'string', description: 'Of the action.', required: false)]
    #[BodyParameter('locale', required: false)]
    public function store(): JsonResponse
    {
        return response()->json();
    }
}
