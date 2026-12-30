<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\UnreadAccess;

use Docuccino\Attributes\Security;

trait MistypedSecurityAction
{
    #[Security('bearer', scopes: 'reports.read')]
    public function fromTrait(): array
    {
        return [];
    }
}
