<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\ResponseFacts;

use Docuccino\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Workbench\App\Data\FormData;

final class UnreadStatusController
{
    #[Response(status: 204)]
    public function destroy(FormData $form, int $status): JsonResponse
    {
        return response()->json($form, $status);
    }
}
