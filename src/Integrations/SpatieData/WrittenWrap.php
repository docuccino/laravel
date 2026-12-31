<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\SpatieData;

use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;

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
     * The type's own arguments, without the wrap.
     *
     * @return list<DType>
     */
    public static function argumentsOf(ClassT $type): array
    {
        return self::on($type) === null ? $type->typeArgs : array_slice($type->typeArgs, 0, -1);
    }
}
