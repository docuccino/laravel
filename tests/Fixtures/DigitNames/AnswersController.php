<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DigitNames;

use Closure;
use Docuccino\Attributes\BodyParameter;
use Docuccino\Attributes\HeaderParameter;
use Docuccino\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AnswersController
{
    #[HeaderParameter('X-Attempt')]
    #[HeaderParameter('X-Trace')]
    public function store(AnswersRequest $request): JsonResponse
    {
        return response()->json();
    }

    #[BodyParameter('3', description: 'The third answer.')]
    public function update(AnswersRequest $request): JsonResponse
    {
        return response()->json();
    }

    public function index(AnswersRequest $request): JsonResponse
    {
        return response()->json();
    }

    public function inline(Request $request): JsonResponse
    {
        $request->validate([
            '3' => 'required|string',
            '4' => ['integer', static function (string $attribute, mixed $value, Closure $fail): void {}],
            '5' => ['string', config('forms.length')],
        ]);

        return response()->json();
    }

    public function score(ScoreData $data): JsonResponse
    {
        return response()->json();
    }

    #[Response(404, type: 'string|int', schemaName: '404')]
    #[Response(200, type: 'array{x: int}|string', schemaName: '0')]
    #[Response(201, type: 'array{y: int}|string', schemaName: '1')]
    public function named(): JsonResponse
    {
        return response()->json();
    }
}
