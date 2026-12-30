<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Links\OperationLinks;
use Docuccino\Laravel\Links\ResponseLinkFacts;
use Docuccino\Laravel\Routing\OasPath;

/** Stands where {@see ResponseLinkFacts} does, and records what the bundle says an operation can be linked by. */
final readonly class BundledLinksExtension implements OperationExtension
{
    public function __construct(private FactsBundle $bundle) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Finalize;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $links = $this->bundle->links(strtoupper($context->httpMethod()), OasPath::of($context->route->uri), $context->route->domain);
        if ($links !== null) {
            $context->notes()->record(OperationLinks::CHANNEL, ResponseLinkFacts::signature($context), $links->toJson());
        }
    }
}
