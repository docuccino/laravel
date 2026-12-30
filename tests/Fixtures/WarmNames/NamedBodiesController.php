<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\WarmNames;

use Docuccino\Attributes\Response;
use Illuminate\Http\JsonResponse;

/** Bodies that ask for a name a class or another body asks for too, and some that only move the slots of those. */
final class NamedBodiesController
{
    #[Response(status: 200, type: Post::class.'|int', schemaName: 'Post')]
    public function named(): JsonResponse
    {
        return response()->json([]);
    }

    #[Response(status: 200, type: Post::class)]
    public function plain(): JsonResponse
    {
        return response()->json([]);
    }

    #[Response(status: 200, type: Other\Post::class)]
    public function other(): JsonResponse
    {
        return response()->json([]);
    }

    #[Response(status: 200, type: 'string|int', schemaName: 'Thing')]
    public function anotherThing(): JsonResponse
    {
        return response()->json([]);
    }

    #[Response(status: 200, type: 'array{id: int}')]
    public function unrelated(): JsonResponse
    {
        return response()->json([]);
    }
}
