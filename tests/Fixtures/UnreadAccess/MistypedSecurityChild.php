<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\UnreadAccess;

final class MistypedSecurityChild extends MistypedSecurityBase
{
    public function onParent(): array
    {
        return [];
    }
}
