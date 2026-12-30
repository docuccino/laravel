<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\SpatieData;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\MapOutputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\CamelCaseMapper;

/** A class camel-casing its names, with one property mapped both ways and one mapped on the way out only. */
#[MapName(CamelCaseMapper::class)]
final class CamelCasedData extends Data
{
    public function __construct(
        public string $fleet_number,
        #[MapName('ref')]
        public string $own_ref,
        #[MapOutputName('label')]
        public string $display_name,
    ) {}
}
