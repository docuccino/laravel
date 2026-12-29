<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\OperationFacts;

use Docuccino\Attributes\Abilities;
use Docuccino\Attributes\OptionallyAuthenticated;
use Docuccino\Attributes\Security;
use Docuccino\Attributes\Unauthenticated;
use Illuminate\Http\JsonResponse;

/** One action for each way an operation says who may call it, the rest being up to its route's middleware. */
final class StatedAccessController
{
    /**
     * Whatever the route asks.
     *
     * Described by its author.
     */
    public function byRoute(): JsonResponse
    {
        return new JsonResponse([]);
    }

    #[Security('main', ['read', 'write'])]
    #[Security('key')]
    public function declared(): JsonResponse
    {
        return new JsonResponse([]);
    }

    #[OptionallyAuthenticated]
    public function optional(): JsonResponse
    {
        return new JsonResponse([]);
    }

    #[Unauthenticated]
    public function open(): JsonResponse
    {
        return new JsonResponse([]);
    }

    #[Abilities('posts:publish', 'posts:read')]
    public function able(): JsonResponse
    {
        return new JsonResponse([]);
    }
}
