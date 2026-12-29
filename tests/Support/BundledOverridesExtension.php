<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Extensions\BuiltIn\AttributeOverridesExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\OperationFact;
use Docuccino\Laravel\Extensions\RecordedExamplesExtension;
use Docuccino\Laravel\Extensions\RouteServersExtension;

/** Stands where {@see AttributeOverridesExtension} does and writes what a bundle says of the operation as a whole. */
#[ExtensionOrder(before: [RecordedExamplesExtension::class, RouteServersExtension::class])]
final class BundledOverridesExtension extends BundledExtension
{
    public function phase(): OperationPhase
    {
        return OperationPhase::Overrides;
    }

    protected function writes(Fact $fact): bool
    {
        return $fact instanceof OperationFact;
    }
}
