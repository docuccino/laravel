<?php

declare(strict_types=1);

namespace Workbench\App\Http\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Workbench\App\Exceptions\PaymentRequiredException;

/**
 * Actions that answer one status two ways: a response they return, and an exception the framework or the
 * exception itself renders. Which one a request gets depends on the request.
 */
final class RefusalBesideAnswerController
{
    public function aborted(Request $request): JsonResponse
    {
        abort_if($request->boolean('refuse'), 404);

        return response()->json(['gone' => true], 404);
    }

    public function thrown(Request $request): JsonResponse
    {
        if ($request->boolean('refuse')) {
            throw new NotFoundHttpException;
        }

        return response()->json(['gone' => true], 404);
    }

    public function missingModel(Request $request): JsonResponse
    {
        if ($request->boolean('refuse')) {
            throw new ModelNotFoundException;
        }

        return response()->json(['gone' => true], 404);
    }

    public function rendered(Request $request): JsonResponse
    {
        if ($request->boolean('refuse')) {
            throw new PaymentRequiredException;
        }

        return response()->json(['balance' => 0], 402);
    }

    /** Either error, or the action's own words for the first. */
    public function twoErrors(Request $request): JsonResponse
    {
        abort_if($request->boolean('refuse'), 402, 'Pay first.');
        if ($request->boolean('render')) {
            throw new PaymentRequiredException;
        }

        return response()->json(['message' => 'Unpaid'], 402);
    }

    public function throttled(Request $request): JsonResponse
    {
        return response()->json(['gone' => true], 429);
    }

    public function sameShape(Request $request): JsonResponse
    {
        if ($request->boolean('refuse')) {
            throw new NotFoundHttpException;
        }

        return response()->json(['message' => 'Archived'], 404);
    }
}
