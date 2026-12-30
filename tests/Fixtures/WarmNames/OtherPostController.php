<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\WarmNames;

use Docuccino\Attributes\Response;
use Illuminate\Http\JsonResponse;

/** A controller of its own, so that a worker claims it apart from its sibling. */
final class OtherPostController
{
    #[Response(status: 200, type: Other\Post::class.'|int', schemaName: 'Thing')]
    public function thing(): JsonResponse
    {
        return response()->json([]);
    }
}
