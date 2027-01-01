<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\SpatieData;

use Spatie\LaravelData\Data;

/** A Data object with another in it. */
final class BylineData extends Data
{
    public function __construct(public string $title, public AuthorData $author) {}
}
