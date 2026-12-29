<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Shared;

use Illuminate\Http\JsonResponse;

/** Holds an action and declares nothing about it. */
abstract class BareController
{
    public function inherited(string $path): JsonResponse
    {
        return response()->json([]);
    }
}
