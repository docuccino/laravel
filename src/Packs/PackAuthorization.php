<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Packs;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\DeclaredAccess;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Facts\AuthorizationFact;
use Docuccino\Core\Packs\PackMiddleware;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Support\RouteAuthentication;

/**
 * States what packs say a route's middleware asks of its caller, in `x-permissions` or `x-abilities`
 * and in a sentence beneath whatever description the operation has.
 *
 * @internal
 *
 * @phpstan-import-type Requirement from AuthorizationFact
 */
class PackAuthorization implements OperationExtension
{
    /**
     * @param  list<string>  $fingerprints
     * @param  bool  $last  whether it speaks after the integrations, whose requirements stay beside its own
     */
    public function __construct(
        private readonly RouteAuthentication $authentication,
        private readonly string $pack,
        public readonly array $fingerprints = [],
        private readonly bool $last = false,
    ) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Security;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        // An operation open to anybody says `security: []`, which a requirement would contradict.
        $requirements = DeclaredAccess::of($context->attributes)->open ? [] : PackMiddleware::distinct($this->requirements($context));
        if ($requirements === []) {
            return;
        }

        /** @var list<Requirement> $stated */
        $stated = $this->last ? AuthorizationFact::requirementsIn($operation->resolvedField('x-permissions'), $operation->resolvedField('x-abilities')) : [];

        $operation->state(new AuthorizationFact(
            PackMiddleware::distinct([...$stated, ...$requirements]),
            Contribution::integration($this->pack, $context->actionSource(), specificity: (int) $this->last),
            PackMiddleware::note($requirements),
        ));
    }

    /** @return list<Requirement> */
    protected function requirements(RouteContext $context): array
    {
        $found = [];
        foreach ($context->route->middleware as $middleware) {
            $entry = $this->authentication->described($context, $middleware);
            $requirement = PackMiddleware::requirement($entry, explode(',', explode(':', $middleware, 2)[1] ?? ''));
            if ($requirement !== null && ($entry['pack'] ?? null) === $this->pack) {
                $found[] = $requirement;
            }
        }

        return $found;
    }
}
