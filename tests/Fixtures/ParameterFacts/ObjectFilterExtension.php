<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\ParameterFacts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Patch\Contribution;

/** States the members of a `filter`, before an attribute names any of them. */
#[ExtensionOrder(priority: Priorities::EARLY)]
final class ObjectFilterExtension implements OperationExtension
{
    public function phase(): OperationPhase
    {
        return OperationPhase::Parameters;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        if (str_contains($context->route->uri, '/objects/')) {
            $by = Contribution::integration('objects');
            $operation->state(new ParameterFact('query', 'filter', null, false, $by, group: true));
            $operation->state(new ParameterFact('query', 'status', ['type' => 'boolean'], false, $by, default: true, memberOf: 'filter'));
            $operation->state(new ParameterFact('query', 'kept', ['type' => 'string'], false, $by, memberOf: 'filter'));
        }
    }
}
