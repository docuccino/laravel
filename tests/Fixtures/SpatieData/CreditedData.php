<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\SpatieData;

use Spatie\LaravelData\Data;

/** A Data object with another in it, whose members a request may choose too. */
final class CreditedData extends Data
{
    public function __construct(public string $title, public RequestOnlyProbeData $author) {}

    /** @return list<string> */
    public static function allowedRequestOnly(): array
    {
        return ['title', 'author'];
    }
}
