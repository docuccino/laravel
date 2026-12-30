<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\SpatieData;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;

/** A class mapped to one literal name, which laravel-data ignores: only a mapper can name a whole class. */
#[MapName('everything')]
final class LiteralNamedData extends Data
{
    public function __construct(
        public string $fleet_number,
    ) {}
}
