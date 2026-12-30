<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Facts;

use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\TypeDeclaration;
use Docuccino\Core\Facts\TypeReader;
use Docuccino\Core\Facts\ValueReader;

/**
 * States every schema an assembled document publishes as a type of its bundle, as {@see TypeDeclaration::toArray()}
 * says one. Each is keyed by its published name, never by the slot it was filed in, so nothing in a bundle turns on
 * the order routes were met.
 *
 * @internal
 */
final class TypeFacts
{
    /**
     * A type the core would refuse is reported to `$problems` and left out, so an identity holding a path of
     * this machine never reaches a bundle.
     *
     * @param  string  $enumNaming  how the document spells the names of an enum
     * @return array<string, array<string, mixed>>
     */
    public static function of(ComponentRegistry $components, ValueReader $problems = new ValueReader, string $enumNaming = RepresentationPolicy::DEFAULT_ENUM_NAMING): array
    {
        $renames = $components->schemaRenames();
        $ids = $components->schemaIds();
        $bases = $components->schemaBases();

        $types = [];
        foreach ($components->schemas() as $slot => $schema) {
            $key = $renames[$slot] ?? (string) $slot;
            $id = $ids[$slot] ?? null;
            $type = self::declaration($id, $components->namespaceOf($id), $bases[$slot] ?? (string) $slot, ComponentNames::rename($schema, $renames))->toArray($enumNaming);
            if (TypeReader::type($type, "types.{$key}", $problems, $enumNaming) !== null) {
                $types[$key] = $type;
            }
        }
        ksort($types, SORT_STRING);

        return $types;
    }

    /**
     * @param  list<string>  $namespace
     * @param  array<string, mixed>  $schema
     */
    private static function declaration(?string $id, array $namespace, string $component, array $schema): TypeDeclaration
    {
        if ($id === null) {
            return new TypeDeclaration($component, $schema);
        }

        [$identity, $view] = [...explode('#', $id, 2), null];
        // Without a namespace this may be a `#[SchemaId]`, which names no class.
        $name = $namespace === [] ? $component : substr((string) $identity, (int) strrpos((string) $identity, '\\') + 1);

        return new TypeDeclaration($name, $schema, $identity, $namespace, $view, $component);
    }
}
