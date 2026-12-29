<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Patch\Layer;
use Docuccino\Laravel\Extensions\PathParametersExtension;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderParametersExtension;

/** Stands where {@see PathParametersExtension} does and writes what a bundle says was found of a path. */
#[ExtensionOrder(priority: Priorities::EARLY, before: [QueryBuilderParametersExtension::class])]
final class BundledPathExtension extends BundledExtension
{
    public static function isFound(Fact $fact): bool
    {
        return $fact instanceof ParameterFact && $fact->in === 'path' && $fact->by->layer !== Layer::Attribute;
    }

    public function phase(): OperationPhase
    {
        return OperationPhase::Parameters;
    }

    protected function writes(Fact $fact): bool
    {
        return self::isFound($fact);
    }
}
