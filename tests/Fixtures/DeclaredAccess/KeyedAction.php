<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredAccess;

use Docuccino\Attributes\Security;

trait KeyedAction
{
    #[Security('key')]
    public function fromTrait(): void {}
}
