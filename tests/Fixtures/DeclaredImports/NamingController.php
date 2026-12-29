<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports;

use Carbon\Carbon;
use Docuccino\Attributes\BodyParameter;
use Docuccino\Attributes\CookieParameter;
use Docuccino\Attributes\HeaderParameter;
use Docuccino\Attributes\PathParameter;
use Docuccino\Attributes\QueryParameter;
use Docuccino\Attributes\Response;
use Docuccino\Attributes\ResponseHeader;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Finish as Shine;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone;
use Illuminate\Http\JsonResponse;
use Workbench\App\Data\WidgetData;

/**
 * A type named each way a file can name one, at every attribute that takes one: `Tone` and `WidgetData` imported,
 * `Shine` an alias, `Texture` a neighbour. `Carbon` is imported so that a full name can start like an imported one.
 * The full names with no slash are what `::class` writes.
 */
final class NamingController
{
    #[PathParameter('path', type: 'Tone')]
    #[QueryParameter('query', type: 'Tone')]
    #[HeaderParameter('X-Header', type: 'Tone')]
    #[CookieParameter('cookie', type: 'Tone')]
    #[BodyParameter('body', type: 'Tone')]
    #[Response(200, type: 'Tone')]
    #[ResponseHeader('X-Sent', type: 'Tone')]
    public function imported(string $path): JsonResponse
    {
        return response()->json([]);
    }

    #[PathParameter('path', type: 'WidgetData')]
    #[QueryParameter('query', type: 'WidgetData')]
    #[HeaderParameter('X-Header', type: 'WidgetData')]
    #[CookieParameter('cookie', type: 'WidgetData')]
    #[BodyParameter('body', type: 'WidgetData')]
    #[Response(200, type: 'WidgetData')]
    #[ResponseHeader('X-Sent', type: 'WidgetData')]
    public function importedClass(string $path): JsonResponse
    {
        return response()->json([]);
    }

    #[PathParameter('path', type: 'Shine')]
    #[QueryParameter('query', type: 'Shine')]
    #[HeaderParameter('X-Header', type: 'Shine')]
    #[CookieParameter('cookie', type: 'Shine')]
    #[BodyParameter('body', type: 'Shine')]
    #[Response(200, type: 'Shine')]
    #[ResponseHeader('X-Sent', type: 'Shine')]
    public function aliased(string $path): JsonResponse
    {
        return response()->json([]);
    }

    #[PathParameter('path', type: 'Texture')]
    #[QueryParameter('query', type: 'Texture')]
    #[HeaderParameter('X-Header', type: 'Texture')]
    #[CookieParameter('cookie', type: 'Texture')]
    #[BodyParameter('body', type: 'Texture')]
    #[Response(200, type: 'Texture')]
    #[ResponseHeader('X-Sent', type: 'Texture')]
    public function neighbour(string $path): JsonResponse
    {
        return response()->json([]);
    }

    #[PathParameter('path', type: 'list<Tone>')]
    #[QueryParameter('query', type: 'list<Tone>')]
    #[HeaderParameter('X-Header', type: 'list<Tone>')]
    #[CookieParameter('cookie', type: 'list<Tone>')]
    #[BodyParameter('body', type: 'list<Tone>')]
    #[Response(200, type: 'list<Tone>')]
    #[ResponseHeader('X-Sent', type: 'list<Tone>')]
    public function listed(string $path): JsonResponse
    {
        return response()->json([]);
    }

    #[PathParameter('path', type: 'Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[QueryParameter('query', type: 'Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[HeaderParameter('X-Header', type: 'Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[CookieParameter('cookie', type: 'Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[BodyParameter('body', type: 'Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[Response(200, type: 'Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[ResponseHeader('X-Sent', type: 'Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    public function qualified(string $path): JsonResponse
    {
        return response()->json([]);
    }

    #[PathParameter('path', type: '\\Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[QueryParameter('query', type: '\\Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[HeaderParameter('X-Header', type: '\\Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[CookieParameter('cookie', type: '\\Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[BodyParameter('body', type: '\\Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[Response(200, type: '\\Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[ResponseHeader('X-Sent', type: '\\Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    public function rooted(string $path): JsonResponse
    {
        return response()->json([]);
    }

    #[PathParameter('path', type: 'Carbon\CarbonImmutable')]
    #[QueryParameter('query', type: 'Carbon\CarbonImmutable')]
    #[HeaderParameter('X-Header', type: 'Carbon\CarbonImmutable')]
    #[CookieParameter('cookie', type: 'Carbon\CarbonImmutable')]
    #[BodyParameter('body', type: 'Carbon\CarbonImmutable')]
    #[Response(200, type: 'Carbon\CarbonImmutable')]
    #[ResponseHeader('X-Sent', type: 'Carbon\CarbonImmutable')]
    public function underAnImport(string $path): JsonResponse
    {
        return response()->json([]);
    }

    #[PathParameter('path', type: 'Missing')]
    #[QueryParameter('query', type: 'Missing')]
    #[HeaderParameter('X-Header', type: 'Missing')]
    #[CookieParameter('cookie', type: 'Missing')]
    #[BodyParameter('body', type: 'Missing')]
    #[Response(200, type: 'Missing')]
    #[ResponseHeader('X-Sent', type: 'Missing')]
    public function unresolvable(string $path): JsonResponse
    {
        return response()->json([]);
    }

    #[PathParameter('path', type: 'texture')]
    #[QueryParameter('query', type: 'texture')]
    #[HeaderParameter('X-Header', type: 'texture')]
    #[CookieParameter('cookie', type: 'texture')]
    #[BodyParameter('body', type: 'texture')]
    #[Response(200, type: 'texture')]
    #[ResponseHeader('X-Sent', type: 'texture')]
    public function miscasedNeighbour(string $path): JsonResponse
    {
        return response()->json([]);
    }

    #[PathParameter('path', type: 'tone')]
    #[QueryParameter('query', type: 'tone')]
    #[HeaderParameter('X-Header', type: 'tone')]
    #[CookieParameter('cookie', type: 'tone')]
    #[BodyParameter('body', type: 'tone')]
    #[Response(200, type: 'tone')]
    #[ResponseHeader('X-Sent', type: 'tone')]
    public function miscasedImport(string $path): JsonResponse
    {
        return response()->json([]);
    }

    #[PathParameter('path', type: 'docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[QueryParameter('query', type: 'docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[HeaderParameter('X-Header', type: 'docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[CookieParameter('cookie', type: 'docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[BodyParameter('body', type: 'docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[Response(200, type: 'docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    #[ResponseHeader('X-Sent', type: 'docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone')]
    public function miscasedFull(string $path): JsonResponse
    {
        return response()->json([]);
    }
}
