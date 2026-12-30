<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredAccess;

use Docuccino\Attributes\OptionallyAuthenticated;
use Docuccino\Attributes\Security;
use Docuccino\Attributes\Unauthenticated;

/** Closes what its parent opened. */
#[Security('child')]
final class SecuredChildController extends OpenController
{
    #[Unauthenticated]
    public function opened(): void {}

    #[OptionallyAuthenticated]
    public function relaxed(): void {}
}
