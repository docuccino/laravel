<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\ParameterFacts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Integrations\Support\QueryParameterSpec;

/** Publishes a `filter` whose members are one object, before an attribute names any of them. */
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
            (new QueryParameterSpec(
                'filter',
                ['type' => 'object', 'properties' => ['status' => ['type' => 'boolean', 'default' => true], 'kept' => ['type' => 'string']]],
                style: 'deepObject',
                explode: true,
            ))->applyTo($operation->parameter('query', 'filter'), Contribution::integration('objects'));
        }
    }
}
