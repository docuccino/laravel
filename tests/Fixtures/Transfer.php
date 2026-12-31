<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures;

/** Money on its way to an account, both sent and answered. */
final readonly class Transfer
{
    public function __construct(public Iban $account) {}
}
