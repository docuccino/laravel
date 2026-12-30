<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredAccess;

use Docuccino\Attributes\Abilities;
use Docuccino\Attributes\OptionallyAuthenticated;
use Docuccino\Attributes\Security;
use Docuccino\Attributes\Unauthenticated;

/** A controller nobody has to sign in for, except where an action says otherwise. */
#[OptionallyAuthenticated]
final class OptionalController
{
    public function plain(): void {}

    #[Security('key')]
    public function secured(): void {}

    #[Abilities('publish')]
    public function able(): void {}

    #[Unauthenticated]
    public function opened(): void {}
}
