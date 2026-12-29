<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Casts;

/** An enum whose name is a cast word in another case. */
enum Date: string
{
    case Today = 'today';
}
