<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Extensions;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\DeclaredAccess;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Facts\SecurityFact;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Support\AuthMiddlewareDetector;
use Docuccino\Laravel\Support\MiddlewareClasses;

/**
 * The security layer (design §Auth detection). `#[Unauthenticated]` marks an operation public by
 * clearing its requirement — an empty `security: []` beats any document-level default. Otherwise a
 * middleware match against `auth_middleware` applies the document's `security.default` at the
 * integration layer, leaving attributes and config free to override.
 *
 * Only the per-operation requirement is decided here; the scheme catalogue and any document-wide
 * requirement come from the assembler.
 */
final class SecurityExtension implements OperationExtension
{
    public function __construct(private readonly MiddlewareClasses $middleware) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Security;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        if (DeclaredAccess::of($context->attributes)->open) {
            $operation->state(new SecurityFact([], Contribution::attribute($context->actionSource())));

            return;
        }

        $requirement = $context->document->defaultSecurity();
        if ($requirement !== null && $requirement !== [] && AuthMiddlewareDetector::matches($context, $this->middleware)) {
            $operation->state(new SecurityFact($requirement, Contribution::integration('security')));
        }
    }
}
