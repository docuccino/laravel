<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\UnreadAccess;

use Docuccino\Attributes\Abilities;
use Docuccino\Attributes\OptionallyAuthenticated;
use Docuccino\Attributes\Response;
use Docuccino\Attributes\Security;
use Docuccino\Attributes\Unauthenticated;

/** Actions that say who may call them, each with one declaration PHP cannot build. */
final class MistypedSecurityController
{
    use MistypedSecurityAction;

    #[Security('bearer', scopes: 'reports.read')]
    public function security(): array
    {
        return [];
    }

    #[Security('bearer', scopes: 'reports.read')]
    #[Response(401, description: 'Wrong one-time code')]
    public function wrongCode(): array
    {
        return [];
    }

    #[Abilities(['reports.read'])]
    public function abilities(): array
    {
        return [];
    }

    #[Security('bearer', scopes: 'reports.read')]
    #[Security('apiKey')]
    public function oneOfTwo(): array
    {
        return [];
    }

    #[Security('bearer', scopes: 'reports.read')]
    #[Unauthenticated]
    public function open(): array
    {
        return [];
    }

    #[Security('bearer', scopes: 'reports.read')]
    #[OptionallyAuthenticated]
    public function optional(): array
    {
        return [];
    }
}
