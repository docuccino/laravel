<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Eloquent;

use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Laravel\Integrations\ApiResources\ToArrayObject;
use Docuccino\Laravel\Integrations\Support\ParsedClassFile;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use ReflectionMethod;

/**
 * The body of a model that writes its own serialised form, whose columns say nothing about what is sent.
 *
 * A method that builds on the framework's form is followed only where it is `toArray()` or a part of it and
 * one `return` adding keys. Any other is left as if it were not there, so its columns stay documented: most
 * change a value or two. One that builds on a form the application itself wrote is an object nothing read.
 *
 * `toArray()` is what every caller but a `jsonSerialize()` or `toJson()` override reaches; those two are
 * skipped by a paginator and by a relation, so which body such a model sends depends on where it stands.
 *
 * @internal
 */
final class WrittenModelBody
{
    public function __construct(private readonly ToArrayObject $toArray = new ToArrayObject) {}

    /**
     * Null where the columns stand. Otherwise the keys written over them, or the object sent in their place:
     * null where nothing read it, empty where it need not be one. `relations` is whether the framework still
     * puts the loaded relations over that object.
     *
     * @return array{over: list<string>}|array{object: array<string, mixed>|null, mayBeEmpty: bool, relations: bool}|null
     */
    public function of(string $fqcn, SchemaContext $context): ?array
    {
        $method = EloquentModelReflector::serialisationOverrides($fqcn)[0] ?? null;
        if ($method === null) {
            return null;
        }

        $name = $method->getName();
        $body = ['object' => null, 'mayBeEmpty' => false, 'relations' => $name === 'attributesToArray'];
        if (self::buildsOnAnother($method)) {
            if (self::isWritten($fqcn)) {
                return $body;
            }

            // A paginator and a relation send `toArray()`, without what the two that encode add to it.
            $first = in_array($name, ['toJson', 'jsonSerialize'], true) ? null : ParsedClassFile::declarationOf($method)?->stmts[0] ?? null;
            $keys = $first instanceof Return_ ? self::addedKeys($first->expr, $name) : null;

            return $keys === null ? null : ['over' => $keys];
        }

        if (! in_array($name, ['toArray', 'attributesToArray'], true)) {
            // Declared anything but an array, `jsonSerialize()` may send any value, as `toJson()` may.
            return (string) $method->getReturnType() === 'array' ? $body : [...$body, 'object' => []];
        }

        $read = $this->toArray->analyzeBody($fqcn, $context, $name);

        return $read !== null && $read['whole'] ? [...$body, 'object' => $read['object'], 'mayBeEmpty' => $read['mayBeEmpty']] : $body;
    }

    /** Whether the application writes the form itself, in one of the methods it is made by or one those build on. */
    private static function isWritten(string $fqcn): bool
    {
        foreach (EloquentModelReflector::serialisationOverrides($fqcn) as $method) {
            $parent = $method->getDeclaringClass()->getParentClass();
            if (! self::buildsOnAnother($method) || $parent !== false && self::isWritten($parent->getName())) {
                return true;
            }
        }

        return false;
    }

    /** Whether the method calls `parent::toArray()`, `$this->attributesToArray()` or the like, wherever in it. */
    private static function buildsOnAnother(ReflectionMethod $method): bool
    {
        return (new NodeFinder)->findFirst(ParsedClassFile::declarationOf($method)->stmts ?? [], static fn (Node $node): bool => ($node instanceof Expr\StaticCall && $node->class instanceof Name && $node->class->toLowerString() === 'parent'
                || $node instanceof Expr\MethodCall && $node->var instanceof Expr\Variable && $node->var->name === 'this')
            && $node->name instanceof Identifier && in_array($node->name->toString(), EloquentModelReflector::SERIALISATION, true)) !== null;
    }

    /**
     * The keys `[...parent::toArray(), 'k' => …]` or `array_merge(parent::toArray(), ['k' => …])` puts beside
     * the framework's own form; null for anything else.
     *
     * @return list<string>|null
     */
    private static function addedKeys(?Expr $expr, string $method): ?array
    {
        [$own, $items] = [null, []];
        if ($expr instanceof Expr\Array_ && ($expr->items[0] ?? null)?->unpack === true) {
            [$own, $items] = [$expr->items[0]->value, array_slice($expr->items, 1)];
        } elseif ($expr instanceof Expr\FuncCall && $expr->name instanceof Name && $expr->name->toLowerString() === 'array_merge') {
            $own = $expr->getArgs()[0]->value ?? null;
            foreach (array_slice($expr->getArgs(), 1) as $added) {
                if (! $added->value instanceof Expr\Array_) {
                    return null;
                }
                $items = [...$items, ...$added->value->items];
            }
        }

        if (! $own instanceof Expr\StaticCall || ! $own->name instanceof Identifier || $own->name->toString() !== $method) {
            return null;
        }

        $keys = [];
        foreach ($items as $item) {
            // PHP makes an integer of a key like '2024', which array_merge() then renumbers.
            if (! $item->key instanceof String_ || (string) (int) $item->key->value === $item->key->value) {
                return null;
            }
            $keys[] = $item->key->value;
        }

        return $keys;
    }
}
