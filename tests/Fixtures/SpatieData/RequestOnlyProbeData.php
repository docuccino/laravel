<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\SpatieData;

use Spatie\LaravelData\Data;

/** A Data class whose requests may ask for some of its members with `?only=`. */
final class RequestOnlyProbeData extends Data
{
    public function __construct(public string $name, public string $email = '') {}

    /** @return list<string> */
    public static function allowedRequestOnly(): array
    {
        return ['name'];
    }
}
