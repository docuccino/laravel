<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateParametersExtension;
use Docuccino\Laravel\Integrations\SpatieData\DataPartialsExtension;
use Docuccino\Laravel\Integrations\TimacdonaldJsonApi\TimacdonaldJsonApiParametersExtension;

/** Stands where {@see JsonApiPaginateParametersExtension} does and writes only that producer's facts. */
#[ExtensionOrder(before: [DataPartialsExtension::class, TimacdonaldJsonApiParametersExtension::class])]
final class BundledPaginationExtension extends BundledParametersExtension
{
    public const string PRODUCER = 'integration:json-api-paginate';

    protected function writes(Fact $fact): bool
    {
        return $fact instanceof ParameterFact && $fact->by->producer === self::PRODUCER;
    }
}
