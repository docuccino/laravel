<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Routing;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Context\RouteDescriptor;
use Docuccino\Core\Extensions\ResolvedExtensions;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Provenance\SourcePathResolver;
use Docuccino\Core\TypeGrammar\DocBlockReader;
use Docuccino\Laravel\Support\MiddlewareName;
use Illuminate\Foundation\Http\FormRequest as LaravelFormRequest;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use ReflectionNamedType;
use Throwable;

/**
 * Builds the framework-agnostic {@see RouteContext} for one discovered route: locates the Laravel
 * {@see Route}, reflects the handler, collects attributes (method beats class), reads the docblock
 * prose, and derives path parameters and route-model bindings. Null when the action can't be
 * reflected, which is the generator's cue to report the route and leave it out.
 *
 * @internal
 */
final class RouteContextBuilder
{
    public function __construct(
        private readonly Router $router,
        private readonly ?SourcePathResolver $pathResolver = null,
        private readonly RouteReflector $reflector = new RouteReflector,
        private readonly AttributeCollector $attributes = new AttributeCollector,
        private readonly DocBlockReader $docblocks = new DocBlockReader,
        private readonly ResolvedRouteIndex $index = new ResolvedRouteIndex,
    ) {}

    /** The router's route a descriptor is a form of, or null when none is. */
    public function route(RouteDescriptor $descriptor): ?Route
    {
        return $this->resolved($descriptor)['route'] ?? null;
    }

    /** Why {@see build()} had no context to give, for whoever reports the route. */
    public function problem(RouteDescriptor $descriptor): Throwable|string
    {
        $resolved = $this->resolved($descriptor);

        return $resolved === null
            ? 'the router has no route with its method, path and host'
            : $resolved['failure'] ?? $this->reflector->problem($resolved['route']);
    }

    /** @return list<string> the middleware the route names that the build could not read */
    public function unreadMiddleware(RouteDescriptor $descriptor): array
    {
        return $this->index->get($descriptor)['unread'] ?? [];
    }

    /**
     * The route and reflection the resolver already produced, or a lookup and fresh reflection where the
     * index is empty, as it is on a container miss.
     *
     * @return array{route: Route, reflected: ReflectedAction|null, failure: Throwable|string|null, unread?: list<string>}|null
     */
    private function resolved(RouteDescriptor $descriptor): ?array
    {
        $resolved = $this->index->get($descriptor);
        if ($resolved !== null) {
            return $resolved;
        }

        $route = $this->locate($descriptor);

        return $route === null ? null : ['route' => $route, 'reflected' => $this->reflector->forRoute($route), 'failure' => null];
    }

    /** The extension set travels whole — see {@see ResolvedExtensions} for why it isn't unpacked here. */
    public function build(
        RouteDescriptor $descriptor,
        DocumentConfig $document,
        TypeEngine $engine,
        ResolvedExtensions $extensions,
        ComponentRegistry $components,
        ?string $method = null,
        ?string $operationId = null,
    ): ?RouteContext {
        ['route' => $route, 'reflected' => $reflected] = $this->resolved($descriptor) ?? ['route' => null, 'reflected' => null];
        if ($route === null || $reflected === null) {
            return null;
        }

        $prose = $this->docblocks->read($reflected->reflection->getDocComment() ?: null);

        $pathParameters = RouteTemplate::parameters($descriptor->uri);
        $optional = RouteTemplate::optional($descriptor->uri);
        $last = $optional === [] ? null : $optional[array_key_last($optional)];
        $lastDefault = $last === null ? null : OptionalSegments::defaultOf($route, $reflected->reflection, $last);

        $documentedMethod = $method ?? $descriptor->primaryMethod();
        $signature = $descriptor->signature($documentedMethod);

        // A `Route::model()` binding runs before implicit binding and resolves on the model's own route key,
        // so it decides the class, takes no `{param:column}`, and is never scoped to a parent.
        $explicit = RouteBindingResolution::explicitModels($this->router, $pathParameters);
        $bindings = [...$this->routeBindings($reflected, $pathParameters), ...$explicit];

        $context = new RouteContext(
            route: $descriptor,
            actionRef: $reflected->actionRef,
            attributes: $this->attributes->collect(
                $reflected,
                static function (Diagnostic $diagnostic) use ($components): void {
                    $components->addDiagnostic($diagnostic);
                },
                $signature,
            ),
            engine: $engine,
            document: $document,
            extensions: $extensions,
            pathParameters: $pathParameters,
            optionalPathParameters: $optional,
            routeBindings: $bindings,
            routeBindingFields: array_diff_key(self::bindingFields($route, $pathParameters), $explicit),
            scopedBindings: array_diff_key(RouteBindingResolution::scoped($route, $pathParameters, $bindings), $explicit),
            customBoundParameters: RouteBindingResolution::custom($this->router, $pathParameters),
            summary: $prose['summary'],
            description: $prose['description'],
            components: $components,
            pathResolver: $this->pathResolver,
            documentedMethod: $documentedMethod,
            allowsTrashedBindings: $route->allowsTrashedBindings(),
            formRequestClass: $this->formRequestClass($reflected),
            operationId: $operationId,
            deprecated: $prose['deprecated'],
            deprecationReason: $prose['deprecationReason'],
            pathParameterConstraints: RouteConstraints::of($route),
            hostParameterConstraints: RouteConstraints::ofHost($route),
            pathParameterDefaults: $last === null || $lastDefault === null ? [] : [$last => $lastDefault],
        );

        // An optional segment's default can be the action parameter's own, which is written where the
        // action is — a trait or a closure's file as readily as the controller's.
        $actionFile = $reflected->reflection->getFileName();
        if ($optional !== [] && is_string($actionFile)) {
            $context->recordDependencyFiles([$actionFile]);
        }

        // Class-level attributes walk the controller's parents, so the whole hierarchy's files key the
        // fragment — an attribute added to a base controller must retire warm fragments.
        if ($reflected->controllerClass !== null) {
            $context->recordDependencyFiles(DeclarationFiles::of($reflected->controllerClass));
        }

        // A route's middleware CLASSES answer what no name can: a middleware extending the framework's
        // authenticator authenticates the way its parent does, and the
        // framework's own subtraction gates on `is_subclass_of`. So their hierarchies key the fragment
        // too — one that stops extending publishes a different document and moves nothing else the key
        // holds. Recorded here rather than in the readers because several of them ask, and one of them
        // asking is enough to make the answer part of what this route was built from.
        foreach ($descriptor->middleware as $middleware) {
            $context->recordDependencyFiles(DeclarationFiles::of(MiddlewareName::name($middleware)));
        }

        return $context;
    }

    /**
     * The FormRequest type-hinted on the action, resolved once here so rule recovery and the
     * implicit-403 authorize probe both read it off the context rather than reflecting again.
     *
     * `Illuminate\Foundation` is the one Illuminate namespace the adapter names without requiring:
     * it ships only in `laravel/framework`, which has no split package to depend on. That is safe
     * rather than lucky — nothing here LOADS the class. `::class` is a compile-time string and
     * `is_subclass_of()` walks the ancestry of `$name` and compares names, so the needle is never
     * autoloaded, and it can only ever match in an application that declares a FormRequest subclass
     * — which is an application that has the framework.
     *
     * @return class-string<LaravelFormRequest>|null
     */
    private function formRequestClass(ReflectedAction $action): ?string
    {
        foreach ($action->reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $name = $type->getName();
            if (is_subclass_of($name, LaravelFormRequest::class)) {
                /** @var class-string<LaravelFormRequest> $name */
                return $name;
            }
        }

        return null;
    }

    /**
     * The degraded lookup for a descriptor the shared index never saw. A URI and a method name one
     * route only until two hosts share them, so the host decides between them.
     *
     * The fallback below applies ONLY to a descriptor that names no host, which is what a resolver that
     * doesn't model hosts produces: it has said nothing to choose by, so the first candidate is the best
     * answer available. A descriptor that DOES name a host and finds no route on it gets nothing —
     * handing it a sibling bound elsewhere would document that sibling's middleware, bindings and action
     * under a host it does not answer on, which is worse than saying nothing.
     */
    private function locate(RouteDescriptor $descriptor): ?Route
    {
        /** @var iterable<Route> $routes */
        $routes = $this->router->getRoutes();

        $fallback = null;
        foreach ($routes as $route) {
            if (! self::hasForm($route, $descriptor)) {
                continue;
            }

            // A form serves only the methods no earlier route took, so the descriptor's may be fewer.
            $methods = array_values(array_filter($route->methods(), 'is_string'));
            if (array_diff($descriptor->methods, $methods) !== []) {
                continue;
            }

            if (RouteHost::of($route) === $descriptor->domain) {
                return $route;
            }

            $fallback ??= $route;
        }

        return $descriptor->domain === null ? $fallback : null;
    }

    /** Whether the descriptor is one of the route's URL forms ({@see RouteTemplate::forms()}). */
    private static function hasForm(Route $route, RouteDescriptor $descriptor): bool
    {
        foreach (RouteTemplate::forms($route->uri()) as $form) {
            if ('/'.ltrim($form['uri'], '/') === $descriptor->uri && $form['omitted'] === $descriptor->omitted) {
                return true;
            }
        }

        return false;
    }

    /**
     * The binding fields restricted to parameters the template actually declares — nothing else could
     * consume one.
     *
     * @param  list<string>  $pathParameters
     * @return array<string, string>
     */
    private static function bindingFields(Route $route, array $pathParameters): array
    {
        return array_filter(
            RouteBindingFields::of($route),
            static fn (string $parameter): bool => in_array($parameter, $pathParameters, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @param  list<string>  $pathParameters
     * @return array<string, string>
     */
    private function routeBindings(ReflectedAction $action, array $pathParameters): array
    {
        $bindings = [];
        foreach ($action->reflection->getParameters() as $parameter) {
            if (! in_array($parameter->getName(), $pathParameters, true)) {
                continue;
            }

            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                $bindings[$parameter->getName()] = $type->getName();
            }
        }

        return $bindings;
    }
}
