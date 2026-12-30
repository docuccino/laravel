<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BodyParameterPrecedence;

use Docuccino\Attributes\BodyParameter;
use Illuminate\Http\JsonResponse;

trait ArchivesOrders
{
    #[BodyParameter('source', type: 'bool', description: 'Of the trait.')]
    public function archive(): JsonResponse
    {
        return response()->json();
    }
}
