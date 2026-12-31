<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures;

use JsonSerializable;

/** Its method doesn't say what it answers. */
final class Envelope implements JsonSerializable
{
    public function __construct(public string $value) {}

    public function jsonSerialize(): mixed
    {
        return ['value' => $this->value];
    }
}
