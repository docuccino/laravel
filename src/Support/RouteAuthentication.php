<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Support;

use Closure;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\MappedResponse;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Inference\ActionRef;
use Docuccino\Core\Inference\ThrowConfidence;
use Docuccino\Core\Inference\ThrowDisposition;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Packs\PackMiddleware;
use Docuccino\Laravel\Exceptions\DefaultExceptionToResponse;
use Docuccino\Laravel\Integrations\InferredHandler\HandlerDeferralReport;
use Docuccino\Laravel\Integrations\Support\FrameworkExceptionTable;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\AuthenticateWithBasicAuth;
use Illuminate\Http\Exceptions\HttpResponseException;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Whether a route refuses a request that carries no credentials, and with which exception. Read from the
 * middleware the route actually runs (groups expanded, `withoutMiddleware()` subtracted), by class through
 * the build's alias map, so an alias of the application's own or a subclass of the framework's
 * authenticator counts and an alias re-pointed elsewhere does not ({@see MiddlewareClasses}).
 *
 * The framework's authenticators refuse whatever the document's configuration says, so this does not
 * depend on `security.auth_middleware`. That pattern still counts where it matches: it is how an author
 * names an authenticator of their own ({@see AuthMiddlewareDetector}). A package's own middleware counts
 * where its integration is enabled for the document, which names each class that reads the user or token
 * itself and what it throws; which classes those are depends on the package's installed version, so the
 * integration owns the list. Each is the entry a pack would have for it, and the build's packs add theirs: the
 * nearest class with an entry answers for a middleware, alone. An entry with `denied` and no `guest` refuses a
 * guest with that same answer.
 *
 * @phpstan-import-type MiddlewareEntry from PackMiddleware
 *
 * @phpstan-type Authenticators array<string, MiddlewareEntry>
 */
final class RouteAuthentication
{
    /**
     * Each framework middleware that refuses a guest, and what it throws. `auth.basic` fails through the
     * guard's `basic()`, which throws the HTTP exception rather than `AuthenticationException`.
     * `auth.session` is not here: it passes a guest through.
     */
    private const REFUSALS = [
        Authenticate::class => 'Illuminate\\Auth\\AuthenticationException',
        AuthenticateWithBasicAuth::class => 'Symfony\\Component\\HttpKernel\\Exception\\UnauthorizedHttpException',
    ];

    /** What an authenticator the configured pattern names is taken to throw. */
    private const PATTERN_REFUSAL = 'Illuminate\\Auth\\AuthenticationException';

    /** @var Closure(DocumentConfig): Authenticators */
    private readonly Closure $authenticators;

    /** @var Authenticators what this build's packs say, which is known once they are read */
    public array $packed = [];

    /**
     * @param  (Closure(DocumentConfig): Authenticators)|null  $authenticators  the middleware the document's
     *                                                                          enabled integrations name: what
     *                                                                          each throws at a guest, and at a
     *                                                                          user or token lacking what the
     *                                                                          entry names
     */
    public function __construct(private readonly MiddlewareClasses $middleware, ?Closure $authenticators = null)
    {
        $this->authenticators = $authenticators ?? static fn (DocumentConfig $document): array => [];
    }

    /**
     * The entry that speaks for a middleware: its class's, or its nearest parent's.
     *
     * @return MiddlewareEntry
     */
    public function described(RouteContext $context, string $middleware): array
    {
        $entries = [...($this->authenticators)($context->document), ...$this->packed];

        return $entries[$this->middleware->nearest($context, $middleware, $entries) ?? ''] ?? [];
    }

    /** The middleware this build's packs answer for with this exception, on a route or not. */
    public function packedWith(string $exception): string
    {
        $named = array_filter($this->packed, static fn (array $entry): bool => in_array($exception, array_map(
            static fn (mixed $answer): string => ltrim((string) $answer, '\\'),
            [$entry['denied'] ?? '', $entry['guest'] ?? ''],
        ), true));

        return implode(', ', array_map(static fn (string $class, array $entry): string => sprintf('%s (pack "%s")', $class, $entry['from'] ?? ''), array_keys($named), $named));
    }

    /**
     * What the route's first authenticator throws for a request without credentials, or null where nothing on
     * the route refuses one.
     */
    public function refusal(RouteContext $context): ?ThrownException
    {
        foreach ($context->route->middleware as $middleware) {
            $entry = $this->described($context, $middleware);
            $answer = $entry['guest'] ?? null;
            if ($answer === null && ! isset($entry['denied'])) {
                $answer = self::REFUSALS[$this->middleware->nearest($context, $middleware, self::REFUSALS) ?? '']
                    ?? (AuthMiddlewareDetector::matchesEntry($context, $middleware, $this->middleware) ? self::PATTERN_REFUSAL : null);
            }
            if ($answer !== null) {
                return $this->thrown($context, $middleware, $answer);
            }
        }

        return null;
    }

    /**
     * The guard arguments of an entry running the framework's authenticator ({@see
     * AuthMiddlewareNames::guardArguments()}), whatever alias the application named it under: they are
     * the middleware's parameters, so the entry is also read as the alias map resolves it.
     */
    public function guardArguments(RouteContext $context, string $middleware): ?string
    {
        return AuthMiddlewareNames::guardArguments($middleware)
            ?? AuthMiddlewareNames::guardArguments($this->middleware->resolve($context, $middleware));
    }

    /**
     * Whether a guest is refused before the action, and so before any gate on the route: by a 401, or by
     * middleware that refuses one with its 403.
     */
    public function refusesGuests(RouteContext $context): bool
    {
        if ($this->refusal($context) !== null) {
            return true;
        }

        foreach ($context->route->middleware as $middleware) {
            if (isset($this->described($context, $middleware)['denied'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * What one middleware entry throws at a user or token lacking what the entry names, with the signal
     * naming it, or null. An entry naming nothing checks the user or token and nothing past it.
     *
     * @return array{signal: string, throw: ThrownException}|null
     */
    public function denial(RouteContext $context, string $middleware): ?array
    {
        $entry = $this->described($context, $middleware);
        // Values the entry states itself are asked for whatever the route names.
        $values = $entry['requires']['values'] ?? [];
        if (! isset($entry['denied']) || (MiddlewareName::bare($middleware) && ! (is_array($values) && array_is_list($values)))) {
            return null;
        }

        return [
            'signal' => ['' => 'middleware', 'tokenAbility' => 'token-middleware'][$entry['requires']['grant'] ?? ''] ?? 'permission-middleware',
            'throw' => $this->thrown($context, $middleware, $entry['denied'], $entry['deniedStatus'] ?? null),
        ];
    }

    /**
     * An answer as the throw it is, for the chain every throw goes through. Its status is the one written, the one
     * the framework gives the class, or the one the engine reads where the middleware throws it. An HTTP exception
     * none of them knows the status of has none here, and any other is sent as a 500 unless something renders it.
     */
    private function thrown(RouteContext $context, string $middleware, string|int $answer, ?int $status = null): ThrownException
    {
        // A status is thrown as `abort()` throws it.
        $class = is_int($answer) ? ($answer === 404 ? NotFoundHttpException::class : HttpException::class) : ltrim($answer, '\\');
        $status ??= is_int($answer) ? $answer : FrameworkExceptionTable::match($class)['status'] ?? null;
        $context->recordDependencyFiles(DeclarationFiles::of($class));

        $read = $status === null ? $this->read($context, $middleware, $class) : null;
        $carriesOwn = DeclarationFiles::isA($class, HttpExceptionInterface::class) || DeclarationFiles::isA($class, HttpResponseException::class);

        return new ThrownException($class, $status === null ? $read->httpStatusHint ?? ($carriesOwn ? null : 500) : (int) $status, [], ThrowConfidence::Certain, ThrowDisposition::Signal, $read?->response);
    }

    /** The one way the middleware throws this class, or null where it has several or none that can be read. */
    private function read(RouteContext $context, string $middleware, string $class): ?ThrownException
    {
        $runs = MiddlewareName::name($this->middleware->resolve($context, $middleware));
        if (! method_exists($runs, 'handle')) {
            return null;
        }

        $method = new ReflectionMethod($runs, 'handle');
        $analysis = $context->engine->analyzeAction(new ActionRef((string) $method->getFileName(), $method->class, 'handle', (int) $method->getStartLine()));
        $context->recordDependencyFiles($analysis->dependencyFiles);
        $throws = array_values(array_filter($analysis->throws, static fn (ThrownException $throw): bool => $throw->exceptionFqcn === $class));

        return count($throws) === 1 ? $throws[0] : null;
    }

    /**
     * Whether the status of an answer is only a stand-in: nothing read one, or the 500 of an exception that has
     * none stands where the application renders it and this build read no answer there.
     */
    public static function guesses(RouteContext $context, ThrownException $throw, MappedResponse $mapped): bool
    {
        return $throw->httpStatusHint === null
            ? $mapped->draft->statusIsUnplaced()
            : $throw->httpStatusHint === 500 && $mapped->mapper instanceof DefaultExceptionToResponse && in_array($throw->exceptionFqcn, array_merge(...array_values($context->notes()->all()[HandlerDeferralReport::CHANNEL] ?? [])), true);
    }
}
