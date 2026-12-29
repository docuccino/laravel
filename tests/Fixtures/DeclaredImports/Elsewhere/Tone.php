<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere;

enum Tone: string
{
    case Warm = 'warm';
    case Cool = 'cool';
}
