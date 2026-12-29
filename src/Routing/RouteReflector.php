<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Routing;

use Closure;
use Composer\Autoload\ClassLoader;
use Docuccino\Core\Inference\ActionRef;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteAction;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use Throwable;

/**
 * Resolves a Laravel {@see Route}'s handler to a {@see ReflectedAction}. Handles the three
 * action shapes: a `Class@method` controller, a single-action invokable class (`__invoke`), and
 * a closure route. Returns null when the handler cannot be reflected (e.g. a string action whose
 * class is missing) so callers can report the route instead.
 *
 * @internal
 */
final class RouteReflector
{
    public function forRoute(Route $route): ?ReflectedAction
    {
        $uses = $route->getAction('uses');

        try {
            if ($uses instanceof Closure) {
                $reflection = new ReflectionFunction($uses);

                return new ReflectedAction(
                    actionRef: new ActionRef(
                        file: (string) $reflection->getFileName(),
                        class: null,
                        method: '{closure}',
                        line: (int) $reflection->getStartLine(),
                    ),
                    reflection: $reflection,
                    controllerClass: null,
                );
            }

            if (is_string($uses)) {
                [$class, $method] = self::named($uses);
                if (! class_exists($class)) {
                    return null;
                }

                // A laravel-actions action answers through another method than the one its route names.
                $method = LaravelActionRouteMethod::resolve($class, $method);

                if (! (new ReflectionClass($class))->hasMethod($method)) {
                    return null;
                }

                $reflection = new ReflectionMethod($class, $method);

                return new ReflectedAction(
                    actionRef: new ActionRef(
                        file: (string) $reflection->getFileName(),
                        class: $class,
                        method: $method,
                        line: (int) $reflection->getStartLine(),
                    ),
                    reflection: $reflection,
                    controllerClass: $class,
                );
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Why {@see forRoute()} answered null: what loading the action threw, or what is not there. Asked once
     * a route is being reported, so the walk over every route carries no reasons.
     */
    public function problem(Route $route): Throwable|string
    {
        $uses = $route->getAction('uses');
        if (! is_string($uses)) {
            return 'its action is neither a controller method nor a closure';
        }

        // Its text is the closure's source, which may hold anything, so it is never quoted.
        if (RouteAction::containsSerializedClosure(['uses' => $uses])) {
            return 'its action is a closure kept in the route cache, which cannot be read back. Run `php artisan route:clear`, then build again';
        }

        [$class, $method] = self::named($uses);

        try {
            return $this->missingController($route)
                ?? sprintf('%s has no method %s()', $class, LaravelActionRouteMethod::resolve($class, $method));
        } catch (Throwable $exception) {
            return $exception;
        }
    }

    /** Where composer finds the class a route's action names, whether or not it loads. */
    public function controllerFile(Route $route): ?string
    {
        $class = self::controller($route);
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $class === null ? false : $loader->findFile($class);
            if ($file !== false) {
                return realpath($file) ?: $file;
            }
        }

        return null;
    }

    /** That the class a route's action names is not there, or null where it is or the action names none. */
    public function missingController(Route $route): ?string
    {
        $class = self::controller($route);

        return $class === null || class_exists($class)
            ? null
            : sprintf('its action names %s, and no such class can be loaded', $class);
    }

    /** The class a route's action names, or null where it names none. */
    private static function controller(Route $route): ?string
    {
        $uses = $route->getAction('uses');

        return is_string($uses) && ! RouteAction::containsSerializedClosure(['uses' => $uses]) ? self::named($uses)[0] : null;
    }

    /**
     * The class and method an action names, whether or not they are there. Laravel's route registrar writes a
     * leading separator (`Route::middleware(…)->get(…, [Foo::class, …])`) and `Route::get()` does not, and both
     * name one controller.
     *
     * @return array{string, string}
     */
    private static function named(string $uses): array
    {
        $named = explode('@', ltrim($uses, '\\'), 2);

        return [$named[0], $named[1] ?? '__invoke'];
    }
}
