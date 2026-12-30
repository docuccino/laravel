<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderParametersExtension;

/**
 * Stands where {@see QueryBuilderParametersExtension} does and takes away every parameter it found, which leaves
 * what no fact states: its 400 and its reports. Nothing before it finds a query parameter.
 */
#[ExtensionOrder(priority: Priorities::EARLY)]
final readonly class BundledQueryBuilderExtension implements OperationExtension
{
    public function __construct(private OperationExtension $found) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Parameters;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $this->found->handle($operation, $context);
        foreach ($operation->parameterKeys() as $key) {
            [$in, $name] = explode(':', $key, 2);
            if ($in === 'query') {
                $operation->removeParameter($in, $name);
                // And what only names the members, which no parameter may stand for.
                $operation->removeParameter($in, explode('[', $name)[0]);
            }
        }
    }
}
