<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports;

use Docuccino\Attributes\BodyParameter;
use Docuccino\Attributes\CookieParameter;
use Docuccino\Attributes\HeaderParameter;
use Docuccino\Attributes\PathParameter;
use Docuccino\Attributes\QueryParameter;
use Docuccino\Attributes\Response;
use Docuccino\Attributes\ResponseHeader;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Finish as Palette;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Shared\BareController;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Shared\Brushes;
use Illuminate\Http\JsonResponse;

/** Means `Finish` by `Palette`, beside a trait that means something else by it. */
final class StatingController extends BareController
{
    use Brushes;

    #[PathParameter('path', type: 'Palette')]
    #[QueryParameter('query', type: 'Palette')]
    #[HeaderParameter('X-Header', type: 'Palette')]
    #[CookieParameter('cookie', type: 'Palette')]
    #[BodyParameter('body', type: 'Palette')]
    #[Response(200, type: 'Palette')]
    #[ResponseHeader('X-Sent', type: 'Palette')]
    public function stated(string $path): JsonResponse
    {
        return response()->json([]);
    }
}
