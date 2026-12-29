<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\ParameterFactApplier;
use Docuccino\Laravel\Extensions\AttributeParametersExtension;
use Docuccino\Laravel\Extensions\SignedRouteParametersExtension;
use Docuccino\Laravel\Routing\OasPath;

/**
 * Stands where {@see SignedRouteParametersExtension} does and writes only what a bundle says. Equal
 * priorities run in order of class name, which this one's would lose, so its place is stated.
 */
#[ExtensionOrder(priority: 1, after: [AttributeParametersExtension::class])]
final class BundledParametersExtension implements OperationExtension
{
    public function __construct(private readonly FactsBundle $bundle) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Parameters;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $facts = $this->bundle->parameters(strtoupper($context->httpMethod()), OasPath::of($context->route->uri), $context->route->domain);
        foreach ($facts as $fact) {
            ParameterFactApplier::apply($fact, $operation);
        }
    }
}
