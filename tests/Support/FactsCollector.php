<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Laravel\Extensions\SignedRouteParametersExtension;
use Docuccino\Laravel\Facts\FactsWriter;

/**
 * Keeps the facts of every route a build visits and writes nothing to the document. It sees only the routes
 * this process builds, so the build has to be a cold one.
 */
final class FactsCollector implements OperationExtension
{
    /** @var list<array{RouteContext, list<ParameterFact>}> */
    private array $operations = [];

    public function __construct(private readonly SignedRouteParametersExtension $producer) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Parameters;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $this->operations[] = [$context, $this->producer->facts($context)];
    }

    public function bundle(): string
    {
        return FactsWriter::write($this->operations);
    }
}
