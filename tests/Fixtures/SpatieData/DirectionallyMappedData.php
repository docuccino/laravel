<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\SpatieData;

use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\MapOutputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\CamelCaseMapper;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;
use Spatie\LaravelData\Mappers\StudlyCaseMapper;

/** Names mapped for both directions with another map for one, and the less usual ways to write a map. */
#[MapName(SnakeCaseMapper::class)]
#[MapInputName(CamelCaseMapper::class)]
#[MapOutputName(StudlyCaseMapper::class)]
final class DirectionallyMappedData extends Data
{
    public function __construct(
        #[MapName('both'), MapInputName('in'), MapOutputName('out')]
        public string $fleet_number,
        public string $display_name,
        #[MapName(new SnakeCaseMapper)]
        public string $ownRef,
        #[MapName('DateTime')]
        public string $opened_at,
        #[MapName(new ReversedNameMapper), MapOutputName('closed')]
        public string $closed_at,
    ) {}
}
