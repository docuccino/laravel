<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Routing;

use Docuccino\Attributes\ExcludeFromDocs;
use Docuccino\Attributes\InDocs;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RouteDescriptor;
use Docuccino\Core\Extensions\Contracts\RouteResolver;
use Docuccino\Core\Support\Glob;
use Docuccino\Laravel\Support\MiddlewareAliases;
use Docuccino\Laravel\Support\MiddlewareClasses;
use Docuccino\Laravel\Support\MiddlewareName;
use Docuccino\Laravel\Support\MiddlewareRegistrations;
use Docuccino\Laravel\Support\MiddlewareResolution;
use Docuccino\Laravel\Support\UnknownDocumentPins;
use Illuminate\Contracts\Container\Container;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Throwable;
use WeakMap;

/**
 * The built-in {@see RouteResolver}: turns the Laravel router into {@see RouteDescriptor}s (design
 * §Route discovery), applying the document's include/exclude patterns and closure filter and honouring
 * `#[ExcludeFromDocs]` / `#[InDocs]`. Controller and closure routes both work.
 *
 * A `Route::fallback()` is described and yielded like any other route — the document's own filters get
 * their say first — carrying the flag the generator omits and reports it on.
 *
 * An `#[InDocs]` key naming no configured document is recorded while filtering and drained by the
 * generator ({@see takeDiagnostics()}): the exclusion it causes leaves no trace in the document, so
 * nothing downstream could ever notice it.
 */
final class LaravelRouteResolver implements RouteResolver
{
    /** @var list<Diagnostic> */
    private array $middlewareDiagnostics = [];

    private readonly MiddlewareRegistrations $registrations;

    private ?bool $bareCoversArguments = null;

    /**
     * The routes a build has asked for their middleware, whichever document it was for.
     *
     * @var WeakMap<Route, true>|null
     */
    private static ?WeakMap $asked = null;

    public function __construct(
        private readonly Router $router,
        private readonly UnknownDocumentPins $pins,
        private readonly RouteReflector $reflector = new RouteReflector,
        private readonly AttributeCollector $attributes = new AttributeCollector,
        private readonly ResolvedRouteIndex $index = new ResolvedRouteIndex,
        // Supplied by the service provider with base_path('vendor'); null disables vendor exclusion.
        private readonly ?VendorRoutePolicy $vendorPolicy = null,
        // How the router gets the middleware registrations it does not have until something constructs
        // the HTTP kernel, which a console build does not ({@see MiddlewareRegistrations}).
        private readonly ?Container $app = null,
    ) {
        $this->registrations = new MiddlewareRegistrations($router, $app);
    }

    /**
     * What the walk found and could not say for itself, emptied as it is read: the `#[InDocs]` keys
     * naming no configured document, whose only effect is a route that is not there
     * ({@see UnknownDocumentPins}), and what the middleware maps could not answer
     * ({@see MiddlewareRegistrations}).
     * Drained by the generator once the walk is complete.
     *
     * @return list<Diagnostic>
     */
    public function takeDiagnostics(): array
    {
        $middleware = $this->middlewareDiagnostics;
        $this->middlewareDiagnostics = [];

        return [...$this->pins->take(), ...$middleware];
    }

    /** One PHP cannot load is a class all the same: what is wrong with it is for the build of its route to say. */
    private static function isClass(string $name): bool
    {
        try {
            return class_exists($name);
        } catch (Throwable) {
            return true;
        }
    }

    public function resolve(DocumentConfig $document): iterable
    {
        $collection = $this->router->getRoutes();
        /** @var iterable<Route> $routes */
        $routes = $collection;

        // Build-constant, and read once rather than per route: filling the router costs a container
        // resolution and the alias map a reflection and an array merge ({@see MiddlewareRegistrations}).
        ['aliases' => $aliases, 'groups' => $groups] = $this->registrations->read($this->record(...));

        $served = new ServedForms($collection);
        $unknown = [];

        foreach ($routes as $route) {
            [$gathered, $excluded, $failure] = $this->gathered($route);
            // Only the registrations explain a name that is no alias and no class. A group is one of them, since
            // what the router holds of it may be a package's additions alone.
            $unread = ! $this->registrations->failed() ? [] : array_values(array_filter(
                array_map(MiddlewareName::name(...), array_diff($gathered, $excluded)),
                static fn (string $name): bool => ! isset($aliases[$name]) && ! self::isClass($name),
            ));
            $descriptor = $this->describe($route, $gathered, $excluded, $failure !== null || $unread !== [], $aliases, $groups);

            // Filters judge the ROUTE, so every form of one route is in a document or none is.
            if (! $this->passesFilters($descriptor, $document, $failure !== null)) {
                continue;
            }

            // Reflect once; the builder reuses this via the shared index.
            $reflected = $this->reflector->forRoute($route);
            if (! $this->passesAttributes($reflected, $descriptor, $document)) {
                continue;
            }

            // Vendor exclusion needs the resolved controller file, hence after reflection.
            if ($this->excludedAsVendor($route, $reflected, $document)) {
                continue;
            }

            foreach ($this->registrations->failed() ? [] : $descriptor->middleware as $entry) {
                $name = MiddlewareName::name($entry);
                if (! isset($aliases[$name]) && ! isset($groups[$name]) && ! self::isClass($name) && $this->app?->bound($name) !== true) {
                    $unknown[$name][] = $descriptor->signature();
                }
            }

            foreach (self::shadowedDiagnostics($descriptor, $served->shadowed($route)) as $diagnostic) {
                $this->record($diagnostic);
            }
            foreach (self::contestedDiagnostics($descriptor, $served->contested($route)) as $diagnostic) {
                $this->record($diagnostic);
            }

            foreach ($served->of($route) as $form) {
                $methods = array_values(array_filter($form['methods'], static fn (string $method): bool => strtoupper($method) !== 'HEAD'));
                if ($methods === []) {
                    continue;
                }

                $described = $form['omitted'] === [] && $form['methods'] === $descriptor->methods
                    ? $descriptor
                    : $descriptor->withForm('/'.ltrim($form['uri'], '/'), $form['methods'], $form['omitted']);

                $this->index->put($described, $route, $reflected, $failure, $unread);

                yield $described;
            }
        }

        ksort($unknown, SORT_STRING);
        foreach ($unknown as $name => $signatures) {
            $this->record(MiddlewareAliases::unknownName((string) $name, $signatures));
        }
    }

    /**
     * Says a route is never reached for some of its methods: another route answers every URL it matches
     * and the router tries that one first, or a later registration of the same URL replaced it. Where
     * only its full form is answered for, it says which shorter paths still reach it.
     *
     * @param  array<string, array{by: string, replaced: bool, reached: list<string>}>  $shadowed
     * @return list<Diagnostic>
     */
    private static function shadowedDiagnostics(RouteDescriptor $descriptor, array $shadowed): array
    {
        /** @var array<string, array{by: string, replaced: bool, reached: list<string>, methods: list<string>}> $grouped */
        $grouped = [];
        foreach ($shadowed as $method => $shadow) {
            $key = serialize([$shadow['replaced'], $shadow['by'], $shadow['reached']]);
            $grouped[$key] ??= [...$shadow, 'methods' => []];
            $grouped[$key]['methods'][] = $method;
        }
        ksort($grouped);

        $diagnostics = [];
        foreach ($grouped as $group) {
            $methods = $group['methods'];
            sort($methods);

            $diagnostics[] = new Diagnostic(
                severity: Severity::Warning,
                code: 'route.shadowed',
                message: match (true) {
                    $group['replaced'] => sprintf('%s is never reached for %s: the route %s, registered after it for the same URL, replaces it.', $descriptor->signature(), implode(', ', $methods), $group['by']),
                    $group['reached'] === [] => sprintf('%s is never reached for %s: the route %s answers every URL it matches, and the router tries that route first.', $descriptor->signature(), implode(', ', $methods), $group['by']),
                    default => sprintf('%s is reached for %s only at %s: the route %s answers every URL it matches with all its segments given, and the router tries that route first.', $descriptor->signature(), implode(', ', $methods), implode(', ', $group['reached']), $group['by']),
                },
                routeSignature: $descriptor->signature(),
                help: match (true) {
                    $group['replaced'] => 'Remove one of the two registrations.',
                    $group['reached'] === [] => 'Remove this route, or narrow the one that answers for it with a constraint or a path of its own.',
                    default => 'Register this route for the paths it is reached at alone, or narrow the one that answers for it with a constraint.',
                },
            );
        }

        return $diagnostics;
    }

    /**
     * Says a URL form of a route is served but not published, because another route's own path is the
     * same path and method, and OpenAPI has room for one.
     *
     * @param  list<array{omitted: list<string>, method: string, path: string, by: string}>  $contested
     * @return list<Diagnostic>
     */
    private static function contestedDiagnostics(RouteDescriptor $descriptor, array $contested): array
    {
        $diagnostics = [];
        foreach ($contested as $contest) {
            if (strtoupper($contest['method']) === 'HEAD') {
                continue;
            }

            $signature = $descriptor->signature($contest['method']);
            $diagnostics[] = new Diagnostic(
                severity: Severity::Error,
                code: 'route.operation-collision',
                message: sprintf(
                    'OpenAPI documents one operation per path and method, and %s %s — %s without {%s} — is held by %s; that form of this route is not in the document.',
                    strtoupper($contest['method']),
                    $contest['path'],
                    $signature,
                    implode('}, {', $contest['omitted']),
                    $contest['by'],
                ),
                routeSignature: $signature,
                help: 'Give one of the two routes a path of its own.',
            );
        }

        return $diagnostics;
    }

    /**
     * The route's middleware, what it goes without, and why the controller could not be asked for its own:
     * that loads the class, and constructs an older-style one. Such a route has only what it was registered
     * with, and is reported rather than built.
     *
     * @return array{list<string>, list<string>, Throwable|string|null}
     */
    private function gathered(Route $route): array
    {
        self::$asked ??= new WeakMap;

        // An empty answer may be what Laravel remembers of a throw the application caught before the build.
        // Asking again constructs the controller, so an answer a build was given is believed.
        if ($route->computedMiddleware === [] && ! isset(self::$asked[$route])) {
            $route->flushController();
        }

        try {
            $middleware = $route->gatherMiddleware();
            self::$asked[$route] = true;

            return [
                self::strings($middleware),
                // Newer Laravel releases ask the controller for this too.
                self::strings($route->excludedMiddleware()),
                $this->reflector->missingController($route),
            ];
        } catch (Throwable $failure) {
            // Laravel remembers it as a route with no middleware, which the next document would believe.
            $route->flushController();

            return [self::strings((array) $route->middleware()), self::strings((array) $route->getAction('excluded_middleware')), $failure];
        }
    }

    /**
     * @param  list<string>  $gathered
     * @param  list<string>  $excluded
     * @param  array<string, string>  $aliases
     * @param  array<array-key, mixed>  $groups
     */
    private function describe(Route $route, array $gathered, array $excluded, bool $failed, array $aliases, array $groups): RouteDescriptor
    {
        $gathered = $this->expandAll($gathered, $groups);
        $excluded = $this->expandAll($excluded, $groups);

        $bareCoversArguments = $this->bareCoversArguments();
        $middleware = self::middleware($gathered, $excluded, $aliases, $bareCoversArguments);

        $descriptor = new RouteDescriptor(
            methods: self::strings($route->methods()),
            uri: '/'.ltrim($route->uri(), '/'),
            name: RouteName::of($route),
            action: $route->getActionName(),
            middleware: $middleware,
            // `->withTrashed()` puts a note and a fact on every bound parameter but touches nothing
            // else the signature already carries, so it has to fold itself in or a warm build keeps
            // answering with the note the route dropped. Binding fields are the same shape of input for
            // a stronger reason: Laravel strips `:slug` out of `uri()`, so `{post}` and `{post:slug}`
            // are the same signature and the same key while typing the parameter differently. Scoping
            // and the application's own binders are the same shape again
            // ({@see RouteBindingResolution}).
            cacheInputs: [
                // Never answered from a fragment stored while its middleware could be read.
                ...($failed ? ['middleware-unread'] : []),
                ...($route->allowsTrashedBindings() ? ['trashed'] : []),
                ...RouteBindingFields::cacheInputs($route),
                ...RouteConstraints::cacheInputs($route),
                ...OptionalSegments::cacheInputs($route),
                ...RouteBindingResolution::cacheInputs($this->router, $route),
                ...self::aliasInputs($middleware, $aliases),
            ],
            domain: RouteHost::of($route),
            fallback: $route->isFallback,
        );

        $unmatched = MiddlewareResolution::unmatchedExclusions($gathered, $excluded, $aliases, $bareCoversArguments);
        if ($unmatched !== [] && ! $failed) {
            $this->record(MiddlewareAliases::unmatchedExclusion($descriptor->signature(), $unmatched));
        }

        return $descriptor;
    }

    private function record(Diagnostic $diagnostic): void
    {
        $this->middlewareDiagnostics[] = $diagnostic;
    }

    /**
     * The route's middleware set: `withoutMiddleware(...)` exclusions subtracted the way the framework
     * subtracts them, in its resolved-class space ({@see MiddlewareResolution}, and
     * {@see MiddlewareAliases} for the map), so a route that opts out of `throttle:api` or `auth` isn't
     * documented with a 429/401 it never enforces, and one that opts out in a spelling the framework does NOT equate keeps the response it
     * does. What survives is handed on in the spelling the route wrote, because the readers downstream
     * are tables of alias AND class names and rewriting an entry into one vocabulary hides it from
     * whoever speaks the other. The one rewrite that hides nothing is dropping a leading `\`, which is
     * not part of a class name ({@see MiddlewareName::normalize()}).
     *
     * @param  list<string>  $gathered
     * @param  list<string>  $excluded
     * @param  array<string, string>  $aliases
     * @return list<string>
     */
    private static function middleware(array $gathered, array $excluded, array $aliases, bool $bareCoversArguments): array
    {
        $kept = array_map(
            MiddlewareName::normalize(...),
            MiddlewareResolution::subtract($gathered, $excluded, $aliases, $bareCoversArguments),
        );

        return array_values(array_unique($kept));
    }

    /**
     * Whether the installed framework's `withoutMiddleware('x')` removes an `x:argument`, as Laravel 13.39
     * to 13.45 did ({@see MiddlewareResolution::subtract()}). Asked of the router's own subtraction rather
     * than of a version, so a backport or a fork answers for itself.
     */
    private function bareCoversArguments(): bool
    {
        return $this->bareCoversArguments ??= $this->router->resolveMiddleware(['docuccino-exclusion-probe:argument'], ['docuccino-exclusion-probe']) === [];
    }

    /**
     * The class each aliased entry resolves to, for the cache key: a reader that asks which class a route
     * runs ({@see MiddlewareClasses}) answers from the alias map, and re-pointing an alias changes no
     * string the route itself carries.
     *
     * @param  list<string>  $middleware
     * @param  array<string, string>  $aliases
     * @return list<string>
     */
    private static function aliasInputs(array $middleware, array $aliases): array
    {
        $inputs = [];
        foreach ($middleware as $entry) {
            $name = MiddlewareName::name($entry);
            if (isset($aliases[$name])) {
                $inputs[] = 'middleware:'.$name.'='.$aliases[$name];
            }
        }

        return array_values(array_unique($inputs));
    }

    /**
     * Every entry with the kernel groups among them expanded to their members (recursively,
     * cycle-guarded), so something registered app-wide via a group — Sanctum's stateful middleware on
     * `api`, a group's `throttle:` — is read as if it were on the route. The members stay in the
     * short-form vocabulary the detectors read, so this widens detection without the wholesale alias
     * resolution `Router::gatherRouteMiddleware()` does.
     *
     * @param  list<string>  $entries
     * @param  array<array-key, mixed>  $groups
     * @return list<string>
     */
    private function expandAll(array $entries, array $groups): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $this->expandMiddleware($entry, $groups, $out, []);
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $groups
     * @param  list<string>  $out
     * @param  list<string>  $visiting  the group names currently being expanded (cycle guard)
     */
    private function expandMiddleware(string $entry, array $groups, array &$out, array $visiting): void
    {
        if (! array_key_exists($entry, $groups) || in_array($entry, $visiting, true)) {
            $out[] = $entry;

            return;
        }

        $members = is_array($groups[$entry]) ? $groups[$entry] : [];
        foreach (self::strings($members) as $member) {
            // A member that names another group is looked up before its parameters are read, which is
            // the order the framework's own expansion uses; anything else has them reattached the way a
            // GROUP reattaches them ({@see MiddlewareName::asGroupMember()}).
            $this->expandMiddleware(
                array_key_exists($member, $groups) ? $member : MiddlewareName::asGroupMember($member),
                $groups,
                $out,
                [...$visiting, $entry],
            );
        }
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        return array_values(array_filter($values, 'is_string'));
    }

    /** @param  bool  $unread  whether the route's middleware is only what it was registered with */
    private function passesFilters(RouteDescriptor $descriptor, DocumentConfig $document, bool $unread): bool
    {
        if ($descriptor->primaryMethod() === 'head') {
            return false;
        }

        $path = ltrim($descriptor->uri, '/');

        if ($document->routeInclude !== [] && ! $this->matchesAny($path, $document->routeInclude)) {
            return false;
        }

        if ($this->matchesAny($path, $document->routeExclude)) {
            return false;
        }

        $filter = $document->routeFilter;

        // A filter may go by the middleware, so it is not asked about a route nobody could read it off:
        // its no would drop the route without a word.
        return $filter === null || $unread || $filter->includes($descriptor);
    }

    /**
     * Whether the default vendor exclusion drops this route. A closure has no controller
     * to judge, so it's never excluded; one that will not load is judged by where composer finds it.
     */
    private function excludedAsVendor(Route $route, ?ReflectedAction $reflected, DocumentConfig $document): bool
    {
        if ($this->vendorPolicy === null) {
            return false;
        }

        $controllerFile = $reflected !== null && $reflected->controllerClass !== null
            ? $reflected->actionRef->file
            : ($reflected === null ? $this->reflector->controllerFile($route) : null);

        return $this->vendorPolicy->excludesVendorRoute($controllerFile, $document->includeVendor);
    }

    private function passesAttributes(?ReflectedAction $reflected, RouteDescriptor $descriptor, DocumentConfig $document): bool
    {
        if ($reflected === null) {
            return true; // unreflectable actions still surface downstream, where they are reported
        }

        $attributes = $this->attributes->collect($reflected);

        if ($attributes->has(ExcludeFromDocs::class)) {
            return false;
        }

        $inDocs = $attributes->first(InDocs::class);
        if ($inDocs === null) {
            return true;
        }

        $this->pins->record($inDocs, $descriptor->signature());

        return in_array($document->key, $inDocs->documents, true);
    }

    /**
     * The include/exclude wildcards, read by the grammar the whole product reads a wildcard by. It was
     * `Str::is` and still means exactly that — {@see Glob} is that grammar written where core can reach
     * it, so a version change's operation scope globs the way a route filter does.
     *
     * @param  list<string>  $patterns
     */
    private function matchesAny(string $path, array $patterns): bool
    {
        return Glob::matchesAny($patterns, $path);
    }
}
