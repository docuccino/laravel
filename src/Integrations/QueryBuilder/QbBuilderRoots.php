<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\QueryBuilder;

use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Inference\ActionRef;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use Throwable;

/**
 * The extra trace roots for an action that is HANDED its builder: a container-injected parameter typed to
 * a `Spatie\QueryBuilder\QueryBuilder` SUBCLASS configures its allow-lists in its own constructor, and no
 * call in the action body leads there — a `new` is not a call the trace descends into. Each such
 * parameter's constructor is a root of its own.
 *
 * The same goes for a class that holds a builder rather than being one, and for either of them built with
 * `new` in a body the trace did reach.
 *
 * Deliberately narrow: only a class that is or declares such a builder, and only a constructor that class
 * declares (the vendor one is never a root). Roots come back in reflection parameter order — source order
 * — and deduped, so the walk stays deterministic and a repeated type is never traced twice.
 *
 * Narrow in one more way: this is the one place a root is CHOSEN from a type hint rather than handed over,
 * so a builder subclass an installed package ships is refused. Tracing it would put a vendor file in the
 * document's allow-lists and in the fragment cache's dependencies, against the engine's never-into-vendor
 * invariant — which the engine cannot enforce here, since a seeded root and an action root reach it alike.
 */
final class QbBuilderRoots
{
    private const QUERY_BUILDER = 'Spatie\\QueryBuilder\\QueryBuilder';

    /**
     * @param  (callable(string): bool)|null  $isVendorFile  the app's vendor boundary; without one nothing
     *                                                       is refused, which is what an in-process test
     *                                                       with no application around it wants
     * @return list<ActionRef>
     */
    public static function forAction(ActionRef $action, ?callable $isVendorFile = null): array
    {
        $roots = [];
        foreach (self::handed($action) as $class) {
            $root = self::forClass($class, $isVendorFile);
            if ($root !== null) {
                $roots[$root->symbol()] = $root;
            }
        }

        return array_values($roots);
    }

    /**
     * Walk every root of the action, and those of the classes a walk finds being built, each once. Hands back
     * every class it asked about, or read a property of: one that holds no builder today may hold one after an edit.
     *
     * @param  callable(ActionRef): mixed  $trace  walks one with the visitor given
     * @param  (callable(string): bool)|null  $isVendorFile
     * @return list<string>
     */
    public static function trace(ActionRef $action, QueryBuilderTraceVisitor $visitor, callable $trace, ?callable $isVendorFile = null): array
    {
        $traced = [];
        $handed = self::handed($action);
        do {
            $roots = [];
            foreach ([...$handed, ...$visitor->built()] as $class) {
                $root = self::forClass($class, $isVendorFile);
                if ($root !== null && ! isset($traced[$root->symbol()])) {
                    $roots[$root->symbol()] = $root;
                }
            }
            foreach ($roots as $root) {
                $traced[$root->symbol()] = true;
                $trace($root);
            }
        } while ($roots !== []);

        $asked = [...$handed, ...$visitor->built()];

        return array_values(array_unique([...$asked, ...$visitor->read(), ...array_merge(...array_map(self::held(...), $asked))]));
    }

    /**
     * @param  (callable(string): bool)|null  $isVendorFile
     */
    private static function forClass(string $class, ?callable $isVendorFile): ?ActionRef
    {
        $constructor = self::builderConstructor($class);
        $file = $constructor?->getFileName();
        if ($constructor === null || ! is_string($file) || ($isVendorFile !== null && $isVendorFile($file))) {
            return null;
        }

        $line = $constructor->getStartLine();

        return new ActionRef($file, $constructor->getDeclaringClass()->getName(), '__construct', $line === false ? 0 : $line);
    }

    /**
     * The action's parameters, or none at all when it can't be reflected — a closure route, or a class this
     * process can't load. Reflection is honest here: the adapter runs inside the application.
     *
     * Autoloading is inside the try on purpose: a class whose file exists but won't compile raises from
     * `class_exists()` itself, and this integration being irrelevant to a route must never cost that route
     * its documentation.
     *
     * @return list<ReflectionParameter>
     */
    private static function parameters(ActionRef $action): array
    {
        try {
            if ($action->class === null || ! class_exists($action->class)) {
                return [];
            }

            return (new ReflectionMethod($action->class, $action->method))->getParameters();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> the classes the action's parameters are typed as */
    private static function handed(ActionRef $action): array
    {
        return self::classes(self::parameters($action));
    }

    /**
     * The constructor to trace for a class, or null when it neither is a builder nor holds one, or the
     * only constructor it has is the package's own — which configures nothing this documents. Null too for one
     * that cannot be loaded.
     */
    private static function builderConstructor(string $fqcn): ?ReflectionMethod
    {
        $constructor = DeclarationFiles::reflect($fqcn)?->getConstructor();
        if ($constructor === null || $constructor->getDeclaringClass()->getName() === self::QUERY_BUILDER) {
            return null;
        }
        $builders = array_filter([$fqcn, ...self::held($fqcn)], static fn (string $class): bool => DeclarationFiles::isA($class, self::QUERY_BUILDER));

        return $builders === [] ? null : $constructor;
    }

    /** @return list<string> the classes its properties, and its parents' own, are typed as */
    private static function held(string $class): array
    {
        $properties = [];
        for ($declares = DeclarationFiles::reflect($class); $declares instanceof ReflectionClass; $declares = $declares->getParentClass()) {
            array_push($properties, ...$declares->getProperties());
        }

        return self::classes($properties);
    }

    /**
     * @param  list<ReflectionParameter|ReflectionProperty>  $typed
     * @return list<string>
     */
    private static function classes(array $typed): array
    {
        $classes = [];
        foreach ($typed as $each) {
            $type = $each->getType();
            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
                $classes[] = $type->getName();
            }
        }

        return array_values(array_unique($classes));
    }
}
