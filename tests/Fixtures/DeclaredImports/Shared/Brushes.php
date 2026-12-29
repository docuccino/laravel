<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Shared;

use Docuccino\Attributes\BodyParameter;
use Docuccino\Attributes\CookieParameter;
use Docuccino\Attributes\HeaderParameter;
use Docuccino\Attributes\PathParameter;
use Docuccino\Attributes\QueryParameter;
use Docuccino\Attributes\Response;
use Docuccino\Attributes\ResponseHeader;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Texture as Palette;
use Illuminate\Http\JsonResponse;

/** An action a controller takes in, which means `Texture` by `Palette`. */
trait Brushes
{
    #[PathParameter('path', type: 'Palette')]
    #[QueryParameter('query', type: 'Palette')]
    #[HeaderParameter('X-Header', type: 'Palette')]
    #[CookieParameter('cookie', type: 'Palette')]
    #[BodyParameter('body', type: 'Palette')]
    #[Response(200, type: 'Palette')]
    #[ResponseHeader('X-Sent', type: 'Palette')]
    public function brushed(string $path): JsonResponse
    {
        return response()->json([]);
    }
}
