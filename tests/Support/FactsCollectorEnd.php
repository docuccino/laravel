<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;

/** The second look {@see FactsCollector} takes at each operation, once nothing is left to state. */
#[ExtensionOrder(priority: Priorities::LAST)]
final class FactsCollectorEnd implements OperationExtension
{
    public function __construct(private readonly FactsCollector $collector) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Finalize;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $this->collector->end($operation);
    }
}
