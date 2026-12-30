<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Laravel\Facts\FactsWriter;
use Docuccino\Laravel\Facts\TypeFacts;
use Docuccino\Laravel\Integrations\FormRequest\CopiedInputParameters;

/**
 * Keeps what each operation recorded: its parameters as they stood once the last was said of them, because
 * an `#[IgnoreParam]` takes its share away later, from the stand-ins' build too; and, through
 * {@see FactsCollectorEnd}, everything else as it stood at the end. It sees only the routes this process builds,
 * so the build has to be a cold one.
 */
#[ExtensionOrder(priority: Priorities::LAST - 1, after: [CopiedInputParameters::class])]
final class FactsCollector implements OperationExtension
{
    /** @var list<array{RouteContext, OperationDraft, list<array<string, mixed>>}> */
    private array $operations = [];

    public function phase(): OperationPhase
    {
        return OperationPhase::Security;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $this->operations[] = [$context, $operation, self::ofParameters($operation, true)];
    }

    /** The operation last handled, as it stands at its end. */
    public function end(OperationDraft $operation): void
    {
        $last = array_key_last($this->operations);
        $this->operations[$last][2] = [...$this->operations[$last][2], ...self::ofParameters($operation, false)];
    }

    /** @return list<array<string, mixed>> */
    private static function ofParameters(OperationDraft $operation, bool $are): array
    {
        return array_values(array_filter($operation->factData(), static fn (array $fact): bool => ($fact['fact'] === ParameterFact::KIND) === $are));
    }

    /** @param  array<string, array<string, mixed>>  $types  as {@see TypeFacts::of()} states them */
    public function bundle(array $types = []): string
    {
        return WrittenBundle::checked(FactsWriter::write($this->operations, $types));
    }
}
