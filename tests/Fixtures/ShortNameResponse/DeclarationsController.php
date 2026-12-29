<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\ShortNameResponse;

use Docuccino\Attributes\BodyParameter;
use Docuccino\Attributes\CookieParameter;
use Docuccino\Attributes\HeaderParameter;
use Docuccino\Attributes\PathParameter;
use Docuccino\Attributes\QueryParameter;
use Docuccino\Attributes\ResponseHeader;
use Illuminate\Http\JsonResponse;
use Workbench\App\Enums\FormChannel;

/** The imported `FormChannel`, named by its short name in every other declaration that carries a type. */
final class DeclarationsController
{
    #[PathParameter('path', type: 'FormChannel')]
    #[QueryParameter('query', type: 'FormChannel')]
    #[HeaderParameter('X-Header', type: 'FormChannel')]
    #[CookieParameter('cookie', type: 'FormChannel')]
    #[BodyParameter('body', type: 'FormChannel')]
    #[ResponseHeader('X-Channel', type: 'FormChannel')]
    public function store(string $path): JsonResponse
    {
        return response()->json([]);
    }
}
