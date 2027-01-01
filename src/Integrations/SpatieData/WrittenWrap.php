<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\SpatieData;

use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\UnionT;

/**
 * The wrap written on a Data object or collection in the expression that returns it — `->wrap('x')`, `->withoutWrapping()` —
 * which laravel-data puts ahead of the class's `defaultWrap()` and `data.wrap`. The engine hands it over as a
 * last type argument, laravel-data's own `Wrap` holding the key, or null for none. What `->additional([...])` adds
 * comes before it, in laravel-data's own `AppendableData`.
 *
 * @internal
 */
final readonly class WrittenWrap
{
    private const WRAP = 'Spatie\\LaravelData\\Support\\Wrapping\\Wrap';

    private const APPENDABLE = 'Spatie\\LaravelData\\Concerns\\AppendableData';

    /** What the engine adds where an `only()` or an `except()` is written on the object, and on nothing else. */
    private const PARTIALS = 'Spatie\\LaravelData\\Support\\Partials\\PartialsCollection';

    private function __construct(public ?string $key) {}

    /** The wrap `$type` was returned under, or null where none is written on it. */
    public static function on(ClassT $type): ?self
    {
        $last = $type->typeArgs === [] ? null : $type->typeArgs[array_key_last($type->typeArgs)];
        if (! $last instanceof ClassT || $last->fqcn !== self::WRAP) {
            return null;
        }

        $key = $last->typeArgs[0] ?? null;

        return new self($key instanceof LiteralT && is_string($key->value) ? $key->value : null);
    }

    /** The members `->additional([...])` was given on `$type`, or null where none is written on it. */
    public static function besideOn(ClassT $type): ?ArrayShapeT
    {
        foreach ($type->typeArgs as $argument) {
            $shape = $argument instanceof ClassT && $argument->fqcn === self::APPENDABLE ? $argument->typeArgs[0] ?? null : null;
            if ($shape instanceof ArrayShapeT) {
                return $shape;
            }
        }

        return null;
    }

    /**
     * Whether an `only()` or an `except()` written on `$type` may leave out one of the members `$published`, or one
     * below them. Leaving out what is not published changes nothing for a reader.
     *
     * @param  list<string>  $published  by the names their properties have, as those calls take them
     */
    public static function leavesOut(ClassT $type, array $published): bool
    {
        foreach ($type->typeArgs as $argument) {
            if (! $argument instanceof ClassT || $argument->fqcn !== self::PARTIALS) {
                continue;
            }

            $written = $argument->typeArgs[0] ?? null;
            if (! $written instanceof ArrayShapeT) {
                return true;
            }

            $given = array_column($written->fields, 'type', 'key');
            [$all, $whole, $below] = self::named($given['except'] ?? null);
            if ($all || array_intersect($published, [...$whole, ...$below]) !== []) {
                return true;
            }

            // Every member named is kept, and `only('*')` alone leaves out none.
            [, $whole, $below] = self::named($given['only'] ?? null);
            if ([...$whole, ...$below] !== [] && (array_diff($published, $whole) !== [] || array_intersect($published, $below) !== [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the names given to one of those calls say, read as laravel-data's `Partial` reads them: `*`, `name`,
     * `{name,email}` or `author.name`.
     *
     * @return array{bool, list<string>, list<string>} whether one is all of them, the members named, and those something below is named of
     */
    private static function named(?DType $names): array
    {
        $all = false;
        $whole = $below = [];
        foreach ($names instanceof UnionT ? $names->members : [$names] as $name) {
            $segments = $name instanceof LiteralT ? explode('.', (string) $name->value) : [''];
            if ($segments[0] === '*') {
                $all = true;
            } elseif (str_starts_with($segments[0], '{') && str_ends_with($segments[0], '}')) {
                $whole = [...$whole, ...array_map(trim(...), explode(',', substr($segments[0], 1, -1)))];
            } elseif (isset($segments[1])) {
                $below[] = $segments[0];
            } elseif ($segments[0] !== '') {
                $whole[] = $segments[0];
            }
        }

        return [$all, $whole, $below];
    }

    /** `$type` as if one were written on it that may leave out any member. */
    public static function leavingOut(ClassT $type): ClassT
    {
        return new ClassT($type->fqcn, [new ClassT(self::PARTIALS), ...$type->typeArgs]);
    }

    /**
     * The type's own arguments, without what the engine adds of the expression.
     *
     * @return list<DType>
     */
    public static function argumentsOf(ClassT $type): array
    {
        return array_values(array_filter($type->typeArgs, static fn (DType $argument): bool => ! $argument instanceof ClassT || ! in_array($argument->fqcn, [self::WRAP, self::APPENDABLE, self::PARTIALS], true)));
    }
}
