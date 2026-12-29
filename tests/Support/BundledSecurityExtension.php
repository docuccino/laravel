<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Facts\AuthorizationFact;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\SecurityFact;

/**
 * Writes what a bundle says of who may call an operation, for every extension that would have found some of it:
 * the bundle has their facts in the order they stated them, and nothing else that runs here writes any.
 */
#[ExtensionOrder(priority: Priorities::FIRST)]
final class BundledSecurityExtension extends BundledExtension
{
    public function phase(): OperationPhase
    {
        return OperationPhase::Security;
    }

    protected function writes(Fact $fact): bool
    {
        return $fact instanceof SecurityFact || $fact instanceof AuthorizationFact;
    }

    protected function state(OperationDraft $operation, RouteContext $context, Fact $fact): void
    {
        if ($fact instanceof SecurityFact) {
            $names = [];
            foreach ($fact->schemes() as $name) {
                $scheme = $this->bundle?->securityScheme($name);
                if ($scheme !== null) {
                    $names[$name] = $context->components->registerSecurityScheme($name, $scheme);
                }
            }
            $fact = new SecurityFact(SecurityFact::renamed($fact->anyOf, $names), $fact->by);
        }

        parent::state($operation, $context, $fact);
    }
}
