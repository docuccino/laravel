<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\UnreadAccess;

use Docuccino\Attributes\Security;

#[Security('bearer', scopes: 'reports.read')]
class MistypedSecurityBase
{
    public function onClass(): array
    {
        return [];
    }
}
