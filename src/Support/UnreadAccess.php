<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Support;

use Docuccino\Attributes\Abilities;
use Docuccino\Attributes\Security;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\DeclaredAccess;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Facts\Access;
use Docuccino\Laravel\Registry\IntegrationToggles;
use RuntimeException;

/**
 * An operation that would say anybody may call it only because the build could not read who may. A requirement
 * that was read, the 401 of an authenticator, a gate's 403 and the author's word each keep the operation. Any other
 * 401 is the action's own and says nothing of who may call it.
 *
 * @internal
 */
final class UnreadAccess extends RuntimeException
{
    private function __construct(string $unread, public readonly string $help)
    {
        parent::__construct($unread.' Without it the document would say that anybody may call this operation.');
    }

    /**
     * @param  list<string>  $middleware  what the route names that the build could not read
     *
     * @throws self
     */
    public static function check(OperationDraft $operation, RouteContext $context, RouteAuthentication $authentication, array $middleware): void
    {
        $attributes = $context->attributes;
        // Only the Sanctum integration publishes abilities, so without it none is missing.
        $unread = $attributes->unread[Security::class]['report']
            ?? (IntegrationToggles::contribute($context->document, 'sanctum') === [] ? null : $attributes->unread[Abilities::class]['report'] ?? null);
        if ($unread === null && $middleware === []) {
            return;
        }

        $access = Access::of($operation->guard()->resolved(), $context->document->documentSecurity());
        $declared = DeclaredAccess::of($attributes);
        if ($declared->open
            || $declared->optional
            || $access['authorization'] !== []
            || ($access['security'] !== [] && ! in_array([], $access['security'], true))
            || ($operation->hasResponse('401') && $authentication->refusal($context) !== null)
            || ($operation->hasResponse('403') && array_filter($context->route->middleware, CanGate::matches(...)) !== [])) {
            return;
        }

        throw $unread !== null
            ? new self($unread->message, (string) $unread->help)
            : new self(
                'What its middleware does could not be read: '.implode(', ', $middleware).'.',
                'Fix what route.middleware-registrations-unreadable reports. Until then the action can say who may call it, with #[Security] or #[Unauthenticated].',
            );
    }
}
