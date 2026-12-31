<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures;

use JsonSerializable;

/** Sent as one string. */
final class Iban implements JsonSerializable
{
    public function __construct(public string $country, public string $digits) {}

    public function jsonSerialize(): string
    {
        return $this->country.$this->digits;
    }
}
