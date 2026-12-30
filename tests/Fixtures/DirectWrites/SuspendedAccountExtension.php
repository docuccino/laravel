<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DirectWrites;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Routing\OasPath;

/** A middleware turns a suspended account away, which no action says. */
final class SuspendedAccountExtension implements OperationExtension
{
    public function phase(): OperationPhase
    {
        return OperationPhase::Errors;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        if (OasPath::of($context->route->uri) !== '/api/forms') {
            return;
        }

        $by = Contribution::integration('shop');
        $response = $operation->response('403');
        $response->setDescription('The account is suspended.', $by);
        $response->content('application/json')->property('reason')->set('type', 'string', $by);
    }
}
