<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Extensions;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Facts\ParameterFactApplier;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Support\MiddlewareClasses;
use Illuminate\Routing\Middleware\ValidateSignature;

/**
 * The `signature` (required) and `expires` (optional — the framework checks it only when present) query
 * parameters a route behind the signed-URL middleware refuses a request without. Recognised by the same
 * {@see MiddlewareClasses} question the implicit 403 asks, so a route never publishes that error without
 * what avoids it; written at the integration layer, so the parameter attributes still win.
 */
final class SignedRouteParametersExtension implements OperationExtension
{
    /** How a request keeps the signature valid: true under any description, so it outlives one written over this. */
    private const SIGNATURE_NOTE = 'Send it, and the link\'s other query parameters, as the link carries them.';

    private const SIGNATURE = 'Signature of the signed link this request is made from. '.self::SIGNATURE_NOTE;

    private const EXPIRES = 'Unix timestamp after which the signed link is no longer accepted. Carried only by links that expire.';

    public function __construct(private readonly MiddlewareClasses $middleware) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Parameters;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        foreach ($this->facts($context) as $fact) {
            ParameterFactApplier::apply($fact, $operation);
        }
    }

    /**
     * @internal
     *
     * @return list<ParameterFact>
     */
    public function facts(RouteContext $context): array
    {
        if (! $this->isSigned($context)) {
            return [];
        }

        $by = Contribution::integration('signed-url', $context->actionSource());

        return [
            new ParameterFact('query', 'signature', 'string', required: true, by: $by, description: self::SIGNATURE, notes: [self::SIGNATURE_NOTE]),
            new ParameterFact('query', 'expires', 'int', required: false, by: $by, description: self::EXPIRES),
        ];
    }

    private function isSigned(RouteContext $context): bool
    {
        foreach ($context->route->middleware as $middleware) {
            if ($this->middleware->runs($context, $middleware, ValidateSignature::class)) {
                return true;
            }
        }

        return false;
    }
}
