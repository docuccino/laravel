<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;

/**
 * Stands where an extension that finds what a request may send does. It lets that one work on a draft of its own,
 * for its reports and the components it registers, and takes nothing over but that the input is validated.
 */
final readonly class BundledRequestExtension implements OperationExtension
{
    public function __construct(private OperationExtension $found) {}

    public function phase(): OperationPhase
    {
        return $this->found->phase();
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $own = new OperationDraft($operation->representation());
        $this->found->handle($own, $context);
        if ($own->validatesInput()) {
            $operation->declareValidatesInput();
        }
    }
}
