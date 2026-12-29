<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Facts\Fact;
use Docuccino\Laravel\Facts\FactsWriter;

/**
 * Keeps what each operation recorded by the end of the parameters phase, which is what the stand-ins have to
 * write there: an `#[IgnoreParam]` takes its share away later, from their build too. It sees only the routes
 * this process builds, so the build has to be a cold one.
 */
#[ExtensionOrder(priority: Priorities::LAST)]
final class FactsCollector implements OperationExtension
{
    /** @var list<array{RouteContext, list<Fact>}> */
    private array $operations = [];

    public function phase(): OperationPhase
    {
        return OperationPhase::Parameters;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $this->operations[] = [$context, $operation->facts()];
    }

    public function bundle(): string
    {
        return FactsWriter::write($this->operations);
    }
}
