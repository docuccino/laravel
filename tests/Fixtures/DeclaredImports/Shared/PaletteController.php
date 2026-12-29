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
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone as Palette;
use Illuminate\Http\JsonResponse;

/** Declares for every controller under it, and means `Tone` by `Palette`. */
#[PathParameter('path', type: 'Palette')]
#[QueryParameter('query', type: 'Palette')]
#[HeaderParameter('X-Header', type: 'Palette')]
#[CookieParameter('cookie', type: 'Palette')]
#[BodyParameter('body', type: 'Palette')]
#[Response(200, type: 'Palette')]
#[ResponseHeader('X-Sent', type: 'Palette')]
abstract class PaletteController
{
    public function inherited(string $path): JsonResponse
    {
        return response()->json([]);
    }
}
