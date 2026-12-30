<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\ResponseExamplesFact;
use Docuccino\Core\Facts\ResponseFact;
use Docuccino\Core\Facts\SettledStatusFact;
use Docuccino\Core\Patch\Contribution;

/**
 * Takes away every response the build found, and states the bundle's in their place. The extensions that find
 * them still run, since what they report and hoist on the way is theirs, but nothing they wrote is kept. It comes
 * last because one that asks what is answered looks for the names this build has for its types.
 */
#[ExtensionOrder(priority: Priorities::LAST)]
final class BundledResponsesExtension extends BundledExtension
{
    private OperationDraft $alone;

    public function phase(): OperationPhase
    {
        return OperationPhase::Finalize;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        // What the build answered still decides which of its types are published, and so what each is called.
        $operation->parameter('cookie', BundledTypes::FOUND)->set('x-found', self::answers($operation), Contribution::fallback());
        foreach ($operation->responseStatuses() as $status) {
            $operation->removeResponse($status);
        }

        $this->alone = new OperationDraft;
        parent::handle($operation, $context);

        // The draft remembers a stand-in it retired, so what a fact failed to bring could have come from there.
        expect(self::answers($operation))->toBe(self::answers($this->alone));
    }

    protected function writes(Fact $fact): bool
    {
        return $fact instanceof ResponseFact || $fact instanceof ResponseExamplesFact || $fact instanceof SettledStatusFact;
    }

    protected function state(OperationDraft $operation, RouteContext $context, Fact $fact): void
    {
        parent::state($this->alone, $context, $fact);
        parent::state($operation, $context, $fact);
    }

    /** @return array<string, array<string, mixed>> */
    private static function answers(OperationDraft $operation): array
    {
        $answers = [];
        foreach ($operation->responseStatuses() as $status) {
            $answers[$status] = $operation->response($status)->freeze()->toArray();
        }

        return $answers;
    }
}
