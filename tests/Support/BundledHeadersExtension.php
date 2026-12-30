<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Laravel\Extensions\RequestHeadersExtension;

/**
 * Stands where {@see RequestHeadersExtension} does, two phases after every other parameter, and writes its facts and
 * what validation adds to those headers.
 */
#[ExtensionOrder(priority: Priorities::LAST)]
final class BundledHeadersExtension extends BundledExtension
{
    public static function isRead(Fact $fact): bool
    {
        return $fact instanceof ParameterFact && $fact->in === 'header' && in_array($fact->by->producer, ['integration:request', 'integration:form-request'], true);
    }

    public function phase(): OperationPhase
    {
        return OperationPhase::Security;
    }

    protected function writes(Fact $fact): bool
    {
        return self::isRead($fact);
    }
}
