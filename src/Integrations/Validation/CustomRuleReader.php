<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Validation;

use Closure;
use Docuccino\Attributes\RuleSchema;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Validation\ValidationRule;
use Docuccino\Core\Inference\ConstValue;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

/**
 * Reads a custom rule class's `#[RuleSchema]` — the class-level contract that makes a rule OBJECT
 * documentable — into rules for the shared chain, the same way a Spatie custom filter class carries a
 * `#[QueryParameter]`. The attribute is the whole contract: the class needn't implement Laravel's
 * `ValidationRule` (a vendor rule works the moment its author adds the attribute), and constructor
 * arguments are ignored — the shape is declared, not computed.
 *
 * A class with no attribute that something else explains ({@see RouteContext::explainsRule()}) reads as one
 * rule named by the class, with whichever constructor arguments could be read. Only where the object does
 * nothing but refuse values ({@see UnreadRule::objectNarrows()}): one that expands to other rules is unknown.
 *
 * Reflection/attribute failures degrade to no facts; nothing is instantiated.
 */
final class CustomRuleReader
{
    /** The constructor parameter types whose default is a plain value, so reading it runs nothing. */
    private const PLAIN = ['int', 'float', 'string', 'bool'];

    /** @param  (Closure(string): bool)|null  $explained  whether something else says what a rule class means */
    public function __construct(private readonly ?Closure $explained = null) {}

    /** @param  ConstValue|null  $written  the `new` that built it, or null where only its class is known */
    public function read(string $fqcn, ?ConstValue $written = null): CustomRuleFacts
    {
        if (! class_exists($fqcn)) {
            return new CustomRuleFacts;
        }

        try {
            $reflection = new ReflectionClass($fqcn);
            $file = $reflection->getFileName();
            $attributes = $reflection->getAttributes(RuleSchema::class);

            if ($attributes === [] && $this->explained !== null && ($this->explained)($fqcn) && UnreadRule::objectNarrows($fqcn)) {
                $constructor = $reflection->getConstructor();

                return new CustomRuleFacts(
                    rules: [new ValidationRule($reflection->getName(), arguments: self::arguments($constructor, $written))],
                    file: $file === false ? null : $file,
                    annotated: true,
                    constructorFile: $constructor?->getFileName() ?: null,
                );
            }

            return new CustomRuleFacts(
                rules: $attributes === [] ? [] : RuleSchemaRules::of($attributes[0]->newInstance()),
                file: $file === false ? null : $file,
                annotated: $attributes !== [],
            );
        } catch (Throwable) {
            return new CustomRuleFacts;
        }
    }

    /**
     * The constructor arguments that are plain values, by parameter name. A method called on the object
     * afterwards may change any of them, so then none is known.
     *
     * @return array<string, scalar|list<scalar>>
     */
    private static function arguments(?ReflectionMethod $constructor, ?ConstValue $written): array
    {
        if ($constructor === null || $written === null || $written->chain !== []) {
            return [];
        }

        $out = [];
        foreach ($constructor->getParameters() as $position => $parameter) {
            $given = array_slice($written->args, $position, $parameter->isVariadic() ? null : 1);
            // Everything from an argument with no position of its own on is unknown, defaults included.
            foreach ($given as $argument) {
                if ($argument->isSpread()) {
                    return $out;
                }
            }

            $value = match (true) {
                $parameter->isVariadic() => self::plainList($given),
                $given === [] => self::plainDefault($parameter),
                $given[0]->isArray() => self::plainList($given[0]->items),
                default => $given[0]->isScalar() ? $given[0]->scalar : null,
            };
            if ($value !== null) {
                $out[$parameter->getName()] = $value;
            }
        }

        return $out;
    }

    /**
     * @param  list<ConstValue>  $items
     * @return list<scalar>|null
     */
    private static function plainList(array $items): ?array
    {
        $out = [];
        foreach ($items as $item) {
            if (! $item->isScalar() || $item->scalar === null) {
                return null;
            }
            $out[] = $item->scalar;
        }

        return $out;
    }

    private static function isOwnConstant(ReflectionParameter $parameter, string $constant): bool
    {
        $class = $parameter->getDeclaringClass();
        if ($class === null || ! str_starts_with($constant, 'self::')) {
            return false;
        }

        $declared = $class->getReflectionConstant(substr($constant, strlen('self::')));

        return $declared !== false && $declared->getDeclaringClass()->getFileName() === $class->getFileName();
    }

    /** @return scalar|null */
    private static function plainDefault(ReflectionParameter $parameter): string|int|float|bool|null
    {
        $type = $parameter->getType();
        if (! $type instanceof ReflectionNamedType || ! in_array($type->getName(), self::PLAIN, true) || ! $parameter->isDefaultValueAvailable()) {
            return null;
        }

        // A value written in another file would have to key the fragment too, so only the class's own constant is read.
        $constant = $parameter->isDefaultValueConstant() ? (string) $parameter->getDefaultValueConstantName() : null;
        if ($constant === null ? str_contains((string) $parameter, '::') : ! self::isOwnConstant($parameter, $constant)) {
            return null;
        }

        $value = $parameter->getDefaultValue();

        return is_scalar($value) ? $value : null;
    }
}
