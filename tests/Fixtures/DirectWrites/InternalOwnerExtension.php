<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DirectWrites;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Routing\OasPath;

/** Says which team answers for an operation, and names it in an answer the application already had. */
final class InternalOwnerExtension implements OperationExtension
{
    public function phase(): OperationPhase
    {
        return OperationPhase::Finalize;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        if (OasPath::of($context->route->uri) !== '/api/forms') {
            return;
        }

        $by = Contribution::integration('shop', specificity: 9);
        $operation->set('x-internal-owner', 'forms-team', $by);
        $operation->response('200')->setDescription('The forms, as the forms team keeps them.', $by);
    }
}
