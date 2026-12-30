<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Sanctum;

use Closure;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\DeclaredAccess;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Facts\SecurityFact;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Integrations\Support\AuthGuardDrivers;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Sets Sanctum security on protected operations, modelling the usual dual-auth reality: a route behind
 * `auth:sanctum` in an app that also runs `statefulApi()` really does accept both a bearer token and a
 * first-party session cookie, so it gets an OR-list `security` of `[{sanctumToken: []},
 * {sanctumStateful: []}]`, each scheme registered once into `components.securitySchemes`.
 *
 * Which modes a document exposes is per-document config (`integrations.sanctum.modes`), so audience
 * segmentation happens per document — the effective set is the route's supported modes ∩ the document's
 * allowed ones. Defers entirely when config already declares security schemes; skips `#[Unauthenticated]`.
 *
 * Whether the route runs an authenticator, and which guard each entry names, are the adapter's answers,
 * handed in: read by class through the build's alias map, so an application's own alias or subclass counts.
 */
final class SanctumSecurityExtension implements OperationExtension
{
    private const DEFAULT_MODES = [SanctumDetector::TOKEN, SanctumDetector::STATEFUL];

    /**
     * @param  Closure(RouteContext): bool  $authenticates  whether the route runs the framework's
     *                                                      authenticator or one the document's pattern names
     * @param  Closure(RouteContext, string): ?string  $guardArguments  an entry's guard arguments, by class
     *                                                                  through the build's alias map
     */
    public function __construct(
        private readonly Closure $authenticates,
        private readonly Closure $guardArguments,
        private readonly ?ConfigRepository $config = null,
        private readonly SanctumDetector $detector = new SanctumDetector,
    ) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Security;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        if ($context->document->securitySchemes() !== []) {
            return;
        }

        if (DeclaredAccess::of($context->attributes)->open) {
            return;
        }

        $modes = $this->effectiveModes($context);
        if ($modes === []) {
            return;
        }

        $contribution = Contribution::integration('sanctum', $context->actionSource());
        $requirement = [];

        foreach ($modes as $mode) {
            $name = $mode === SanctumDetector::STATEFUL
                ? $context->components->registerSecurityScheme(SanctumScheme::STATEFUL, SanctumScheme::stateful($this->sessionCookie($context)))
                : $context->components->registerSecurityScheme(SanctumScheme::TOKEN, SanctumScheme::token());

            $requirement[] = [$name => []];
        }

        $operation->state(new SecurityFact($requirement, $contribution));
    }

    /**
     * The route's supported modes ∩ the document's allowed set, keeping token-before-stateful order.
     *
     * @return list<string>
     */
    private function effectiveModes(RouteContext $context): array
    {
        $allowed = $this->allowedModes($context);
        $supported = $this->detector->supportedModes(
            $context->route->middleware,
            AuthGuardDrivers::map($this->config?->get('auth.guards')),
            $this->defaultGuard(),
            fn (): bool => ($this->authenticates)($context),
            fn (string $middleware): ?string => ($this->guardArguments)($context, $middleware),
        );

        return array_values(array_filter($supported, static fn (string $mode): bool => in_array($mode, $allowed, true)));
    }

    /**
     * @return list<string>
     */
    private function allowedModes(RouteContext $context): array
    {
        $modes = $context->document->integration('sanctum')['modes'] ?? null;
        if (! is_array($modes)) {
            return self::DEFAULT_MODES;
        }

        $filtered = array_values(array_filter(
            array_map(static fn (mixed $m): string => is_string($m) ? $m : '', $modes),
            static fn (string $m): bool => in_array($m, self::DEFAULT_MODES, true),
        ));

        return $filtered === [] ? self::DEFAULT_MODES : $filtered;
    }

    /**
     * The cookie the stateful scheme names — {@see SanctumCookie}, which also decides whether the value
     * is one anybody chose. That report is raised once for the document by {@see SanctumCookieReport},
     * not here: one cookie name reaches every stateful operation, so reporting it per route said the
     * same thing once per route.
     */
    private function sessionCookie(RouteContext $context): string
    {
        return SanctumCookie::resolve(
            $context->document->integration('sanctum')['cookie'] ?? null,
            $this->config?->get('session.cookie'),
        );
    }

    /** The app's default auth guard, for resolving bare `auth`. */
    private function defaultGuard(): string
    {
        return AuthGuardDrivers::defaultGuard($this->config?->get('auth.defaults.guard'));
    }
}
