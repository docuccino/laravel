<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports;

use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Finish as Palette;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Shared\PaletteController;
use Illuminate\Http\JsonResponse;

/** Means `Finish` by `Palette`, and declares nothing with it: what its base declares is all there is. */
final class PlainController extends PaletteController
{
    public function own(string $path): JsonResponse
    {
        return response()->json([]);
    }
}
