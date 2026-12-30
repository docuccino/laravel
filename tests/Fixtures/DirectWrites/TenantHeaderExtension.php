<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DirectWrites;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Routing\OasPath;

/** Every form belongs to a tenant, which the request names in a header. */
final class TenantHeaderExtension implements OperationExtension
{
    public function phase(): OperationPhase
    {
        return OperationPhase::Parameters;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        if (! str_starts_with(OasPath::of($context->route->uri), '/api/forms')) {
            return;
        }

        $by = Contribution::integration('shop');
        $header = $operation->parameter('header', 'X-Tenant');
        $header->setDescription('The tenant to act for.', $by);
        $header->setRequired(true, $by);
        $header->schema()->set('type', 'string', $by);
    }
}
