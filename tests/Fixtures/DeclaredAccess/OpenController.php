<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredAccess;

use Docuccino\Attributes\Abilities;
use Docuccino\Attributes\OptionallyAuthenticated;
use Docuccino\Attributes\Security;
use Docuccino\Attributes\Unauthenticated;

/** A controller anybody may call, except where an action says otherwise. */
#[Unauthenticated]
class OpenController
{
    use KeyedAction;

    public function plain(): void {}

    #[Security('key')]
    public function secured(): void {}

    #[OptionallyAuthenticated]
    public function optional(): void {}

    #[Abilities('publish')]
    public function able(): void {}

    #[Security('key', scopes: 'reports.read')]
    public function mistyped(): void {}

    #[Security('key')]
    #[Unauthenticated]
    public function both(): void {}
}
