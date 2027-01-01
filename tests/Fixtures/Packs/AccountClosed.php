<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Packs;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Sent as the 410 its constructor fixes, which only its source says. */
final class AccountClosed extends HttpException
{
    public function __construct()
    {
        parent::__construct(410);
    }
}
