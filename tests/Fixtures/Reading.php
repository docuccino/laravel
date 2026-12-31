<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures;

use JsonSerializable;

/** Sent as a number, or as null. */
final class Reading implements JsonSerializable
{
    public function __construct(public ?float $value) {}

    public function jsonSerialize(): int|float|null
    {
        return $this->value;
    }
}
