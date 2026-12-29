<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\TypedFact;
use Docuccino\Laravel\Routing\OasPath;

/**
 * Stands where a built-in extension does, and states its share of what a bundle says instead of finding any. With
 * no bundle it states nothing, for an extension whose share another stand-in states.
 */
abstract class BundledExtension implements OperationExtension
{
    public function __construct(protected readonly ?FactsBundle $bundle = null) {}

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        if ($this->bundle === null) {
            return;
        }

        $facts = $this->bundle->facts(strtoupper($context->httpMethod()), OasPath::of($context->route->uri), $context->route->domain);
        if ($facts === null) {
            BundledOmissions::record($context);

            return;
        }

        foreach ($facts as $fact) {
            if ($this->writes($fact)) {
                $this->state($operation, $context, $fact);
            }
        }
    }

    abstract protected function writes(Fact $fact): bool;

    protected function state(OperationDraft $operation, RouteContext $context, Fact $fact): void
    {
        $schema = $fact instanceof TypedFact ? $fact->schema() : null;
        $operation->state($schema === null ? $fact : $fact->withSchema(BundledTypes::marked($schema)));
    }
}
