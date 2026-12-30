<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Facts\BodyFact;
use Docuccino\Core\Facts\Fact;
use Docuccino\Laravel\Extensions\AttributeRequestBodyExtension;

/** Stands where {@see AttributeRequestBodyExtension} does, after whatever finds a body, and writes all that is said of one. */
#[ExtensionOrder(priority: Priorities::LATE)]
final class BundledBodyExtension extends BundledExtension
{
    public function phase(): OperationPhase
    {
        return OperationPhase::Request;
    }

    protected function writes(Fact $fact): bool
    {
        return $fact instanceof BodyFact;
    }
}
