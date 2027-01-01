<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Packs;

use Illuminate\Http\JsonResponse;

/** Answers for itself, with a 409. */
final class AccountUnpaid extends AccountMissing
{
    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => 'Unpaid.'], 409);
    }
}
