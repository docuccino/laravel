<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports;

/** Named by its neighbours with no import at all. */
enum Texture: string
{
    case Smooth = 'smooth';
    case Ribbed = 'ribbed';
}
