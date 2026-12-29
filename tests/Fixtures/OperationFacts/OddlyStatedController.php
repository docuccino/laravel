<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\OperationFacts;

use Docuccino\Attributes\Abilities;
use Docuccino\Attributes\Group;
use Docuccino\Attributes\OperationId;
use Docuccino\Attributes\Security;
use Illuminate\Http\JsonResponse;

/** Attributes holding what PHP allows and a facts bundle does not. */
final class OddlyStatedController
{
    public function plain(): JsonResponse
    {
        return new JsonResponse([]);
    }

    #[Group('')]
    public function unnamedGroup(): JsonResponse
    {
        return new JsonResponse([]);
    }

    #[Group("Posts\nand comments")]
    public function brokenGroup(): JsonResponse
    {
        return new JsonResponse([]);
    }

    #[OperationId('')]
    public function noId(): JsonResponse
    {
        return new JsonResponse([]);
    }

    #[Security('')]
    public function unnamedScheme(): JsonResponse
    {
        return new JsonResponse([]);
    }

    #[Abilities('')]
    public function unnamedAbility(): JsonResponse
    {
        return new JsonResponse([]);
    }
}
