<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Packs;

use Docuccino\Attributes\BodyParameter;

/** The rules and throws of these actions are scripted on the stub engine. */
final class TransferController
{
    /** @return array<string, mixed> */
    public function store(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    #[BodyParameter('account', format: 'from-parameter')]
    public function declared(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function other(): array
    {
        return [];
    }
}
