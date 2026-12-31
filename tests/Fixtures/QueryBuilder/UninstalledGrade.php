<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\QueryBuilder;

use Vendor\Contracts\Graded;

/** Loading it throws, since its interface comes from a package that is not installed. */
enum UninstalledGrade: string implements Graded
{
    case High = 'high';
    case Low = 'low';
}
