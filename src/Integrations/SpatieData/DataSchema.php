<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\SpatieData;

use Closure;
use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\Contracts\TypeToSchema;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Schema\ComponentHoist;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Extensions\Schema\DocumentedExamples;
use Docuccino\Core\Extensions\Schema\MockHints;
use Docuccino\Core\Extensions\Schema\PropertyAnnotations;
use Docuccino\Core\Extensions\Schema\SchemaIdentity;
use Docuccino\Core\Extensions\Schema\SchemaResult;
use Docuccino\Core\Extensions\Schema\SchemaUnion;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Laravel\Integrations\Support\DateWireFormat;
use Docuccino\Laravel\Integrations\Support\PageComponent;
use Docuccino\Laravel\Integrations\Support\PaginationParts;
use Docuccino\Laravel\Integrations\Support\SpatieDataEnvelope;

/**
 * Maps a `spatie/laravel-data` Data class and its collections to a schema, superseding the core class
 * mapper for Data types by running earlier in the chain. A Data class hoists to a reusable component,
 * named by `#[SchemaName]` (else the short class name) and pinned by `#[SchemaId]` (else the FQCN) for
 * diff identity, with properties from the engine's {@see ClassMetadata} refined by the reflected spatie
 * facts: `#[Hidden]` drops, `#[MapOutputName]`/`#[MapName]` renames, an `Optional`/`Lazy` marker makes
 * the property non-required and is stripped from the rendered type. Nested Data recurses through the
 * chain, cycle-broken via the reserved component name.
 *
 * The two vendor quirks that matter:
 * - the paginated variants render spatie's OWN envelope ({@see SpatieDataEnvelope}), not Laravel's
 *   resource envelope — `links` is an array of `{url,label,active}` and meta carries `*_page_url`.
 * - a paginated collection is always wrapped (`PaginatedCollectionIsAlwaysWrapped`), so its envelope's
 *   items key IS the wrap key; it never picks up a second outer wrap. That envelope hoists to a
 *   shared component of its own ({@see PageComponent}), one per Data class and kind.
 *
 * Wrapping otherwise applies only at the response root ({@see SchemaContext::atRoot()}), from
 * {@see WrapResolver} — so a nested Data property's shared `$ref` stays wrap-free. A root union is
 * still the root on every arm, so each arm carries the envelope its own class resolves.
 *
 * That root-only rule is a decision about the DOCUMENT, not a claim about the runtime: spatie unwraps
 * a nested single Data object but re-wraps a nested COLLECTION, so a global `data.wrap` puts one on
 * the wire that this schema does not describe. The shape is not modelled because a `#[WithTransformer]`
 * replaces serialisation and cannot be read statically — a component is shared, and one caller's
 * envelope would travel to every other. {@see NestedCollectionWrap} tells the author instead.
 */
#[ExtensionOrder(priority: Priorities::EARLY)]
final class DataSchema implements TypeToSchema
{
    /** Whether the object being built leaves members out, as `only('author.name')` has one below it do too. */
    private bool $isLeavingOut = false;

    private readonly NestedCollectionWrap $nestedWrap;

    private readonly WrittenDate $dates;

    /**
     * @param  string  $dateFormat  the first of the app's `data.date_format` (a PHP date() format), which
     *                              laravel-data's date transformer writes with unless given its own
     * @param  array<string, string>  $transformers  the app's `data.transformers` ({@see WrittenDate})
     */
    public function __construct(
        private readonly DataClassReflector $reflector = new DataClassReflector,
        private readonly ComponentHoist $hoist = new ComponentHoist,
        string $dateFormat = DateWireFormat::DEFAULT_FORMAT,
        private readonly WrapResolver $wrap = new WrapResolver,
        array $transformers = WrittenDate::DEFAULT_TRANSFORMERS,
    ) {
        $this->nestedWrap = new NestedCollectionWrap($this->reflector, $this->wrap);
        $this->dates = new WrittenDate($this->reflector, $dateFormat, $transformers);
    }

    public function supports(DType $type): bool
    {
        return $type instanceof ClassT
            && (DataClassReflector::isData($type->fqcn) || DataClassReflector::isDataCollection($type->fqcn));
    }

    public function toSchema(DType $type, SchemaContext $context): ?SchemaResult
    {
        if (! $type instanceof ClassT) {
            return null;
        }

        if (DataClassReflector::isDataCollection($type->fqcn)) {
            return $this->collection($type, $context);
        }

        return $this->besideRoot($this->wrapRoot($this->object($type, $context), $type, $context), $type, $context);
    }

    /** A root Data object with what `->additional([...])` puts beside its members, or beside its wrap. */
    private function besideRoot(SchemaResult $result, ClassT $type, SchemaContext $context): SchemaResult
    {
        $shape = $context->atRoot() ? WrittenWrap::besideOn($type) : null;
        if ($shape === null) {
            return $result;
        }

        $members = ['type' => 'object', 'properties' => []];
        $required = [];
        foreach ($shape->fields as $field) {
            $values = $field->type instanceof UnionT ? $field->type->members : [$field->type];
            // A closure is called for the value, and what it returns isn't in the type. Where this member is left
            // out, one of that name may still be sent: the class's own, or one given where nothing read it.
            $open = $field->optional || array_filter($values, static fn (DType $value): bool => $value instanceof ClassT && $value->fqcn === Closure::class) !== [];
            $members['properties'][$field->key] = $open ? [] : $context->convert($field->type);
            if (! $field->optional) {
                $required[] = (string) $field->key;
            }
        }
        if ($required !== []) {
            $members['required'] = $required;
        }

        $own = isset($result->schema['$ref'])
            ? array_map(fn (PropertyMetadata $property): string => $this->reflector->outputName($type->fqcn, $property->name), $context->engine()->classMetadata(new ClassRef($type->fqcn))->properties)
            : array_keys(is_array($result->schema['properties'] ?? null) ? $result->schema['properties'] : []);

        // It takes the place of a member of that name, so the schema of the class isn't true of this body.
        return new SchemaResult(
            array_intersect($own, array_keys($members['properties'])) === [] ? ['allOf' => [$result->schema, $members]] : $members,
            $result->confidence,
        );
    }

    /** Wraps a root Data object under its wrap key; nested or unwrapped results pass through. */
    private function wrapRoot(SchemaResult $result, ClassT $type, SchemaContext $context): SchemaResult
    {
        if (! $context->atRoot()) {
            return $result;
        }

        $fqcn = $type->fqcn;

        // `defaultWrap()` is inheritance-answered, so the envelope can be decided in a file this class
        // does not name. Keying every declaration file over-keys the unwrapping scan, which reads only
        // the class's own file — and over-keying is a cost where under-keying is a bug.
        $context->dependsOn(...DeclarationFiles::of($fqcn));

        // What the action wrote on the object settles it, whatever the class says of itself.
        $written = WrittenWrap::on($type);
        $unsettled = $written === null ? $this->wrap->diagnose($fqcn) : null;
        if ($unsettled !== null) {
            $context->diagnostic($unsettled);
        }

        $key = $written === null ? $this->wrap->key($fqcn) : $written->key;
        if ($key === null) {
            return $result;
        }

        return new SchemaResult([
            'type' => 'object',
            'properties' => [$key => $result->schema],
            'required' => [$key],
        ], $result->confidence);
    }

    private function object(ClassT $type, SchemaContext $context): SchemaResult
    {
        $fqcn = $type->fqcn;
        $facts = $this->reflector->classFacts($fqcn);
        $metadata = $context->engine()->classMetadata(new ClassRef($fqcn));

        // Editing a property type, #[Hidden] or MapName must invalidate the warm fragment.
        $context->dependsOn(...$metadata->dependencyFiles);

        // An unexpandable Data class degrades to a bare object without reserving a component name —
        // there's no body, so nothing can self-reference it.
        if ($metadata->properties === []) {
            return new SchemaResult(['type' => 'object'], 0.4);
        }

        // Published beside the class's own component, which still says what every other route sends.
        $published = $this->published($fqcn, $context);
        $leavesOut = $this->isLeavingOut || WrittenWrap::leavesOut($type, $published) || ($context->atRoot() && $this->lessOnRequest($fqcn));
        $schemaId = $leavesOut ? SchemaIdentity::publishedId($fqcn, ComponentRegistry::SPARSE) : $facts['schemaId'];

        $build = function () use ($fqcn, $metadata, $context, $leavesOut, $published): array {
            $properties = [];
            $required = [];
            $keys = [];
            // Every name the deny-list was weighed against, the hidden ones included — a Data class hides
            // by the PROPERTY's name, so this is the property list and not the mapped keys below.
            $considered = [];
            $unread = [];
            foreach ($metadata->properties as $property) {
                $considered[] = $property->name;

                if (! in_array($property->name, $published, true)) {
                    continue;
                }

                $clean = self::stripMarkers($property->type);
                $schema = $this->propertySchema($fqcn, $property->name, $clean, $context);
                if ($property->summary !== null) {
                    $schema['description'] = $property->summary;
                }
                $default = $this->reflector->propertyDefault($fqcn, $property->name);
                if ($default['hasDefault'] && $default['value'] !== null) {
                    $schema['default'] = $default['value'];
                }

                $key = $this->reflector->outputName($fqcn, $property->name);
                $keys[$property->name] = $key;
                $mapper = $this->reflector->unreadMapper($fqcn, $property->name, input: false);
                if ($mapper !== null) {
                    $unread[$mapper] = DataClassReflector::unreadMapperDiagnostic($fqcn, $mapper, input: false);
                }
                $properties[$key] = $schema;

                // Required even when nullable — spatie still emits the key carrying `null`, so
                // nullability lives in the value's type union. Only an Optional/Lazy marker changes this.
                if (! $this->reflector->isPropertyOptional($fqcn, $property->name)) {
                    $required[] = $key;
                }
            }

            foreach ([...array_values($unread), ...SchemaIdentity::unmatchedHidden($fqcn, $considered)] as $diagnostic) {
                $context->diagnostic($diagnostic);
            }

            $object = ['type' => 'object', 'properties' => $properties];
            if ($required !== [] && ! $leavesOut) {
                $object['required'] = $required;
            }

            // #[MapName] can rename a property on the wire, so a declaration follows the property to
            // whatever key it publishes under — the docblock example (30) first, so the attribute (40)
            // beats it, as the description written in the loop above is beaten.
            $object = DocumentedExamples::applyTo($context, $object, $fqcn, $metadata->properties, $keys);
            $object = PropertyAnnotations::applyTo($context, $object, $fqcn, $keys);

            return MockHints::applyTo($context, $object, $fqcn, $keys);
        };

        return $this->hoist->hoist($context, $fqcn, function () use ($build, $leavesOut): array {
            [$outer, $this->isLeavingOut] = [$this->isLeavingOut, $leavesOut];
            try {
                return $build();
            } finally {
                $this->isLeavingOut = $outer;
            }
        }, $facts['schemaName'], $schemaId);
    }

    /** @return list<string> the properties of a Data class that its component has a member for */
    private function published(string $fqcn, SchemaContext $context): array
    {
        $properties = array_column($context->engine()->classMetadata(new ClassRef($fqcn))->properties, 'name');
        $hidden = $this->reflector->classFacts($fqcn)['hidden'];

        return array_values(array_filter($properties, fn (string $property): bool => ! in_array($property, $hidden, true) && ! $this->reflector->isPropertyHidden($fqcn, $property)));
    }

    /** Whether a request may have members of a returned object left out, by `only` or `except`. */
    private function lessOnRequest(string $fqcn): bool
    {
        return array_intersect($this->reflector->requestPartials($fqcn), ['only', 'except']) !== [];
    }

    /**
     * One property's schema, special-casing the two shapes the generic class mapper gets wrong: a
     * `#[DataCollectionOf(X)]` collection is an array of X, and a `DateTimeInterface` is whatever its
     * transformer writes ({@see WrittenDate}).
     *
     * @return array<string, mixed>
     */
    private function propertySchema(string $fqcn, string $property, DType $clean, SchemaContext $context): array
    {
        $wrapped = $this->nestedWrap->diagnose($fqcn, $property, $clean);
        if ($wrapped !== null) {
            $context->diagnostic($wrapped);
        }

        $item = $this->reflector->dataCollectionOf($fqcn, $property);
        if ($item !== null) {
            return ['type' => 'array', 'items' => $context->convert(new ClassT($item))];
        }

        $dateClass = self::dateClass($clean);
        $serialized = $dateClass !== null ? $this->dates->schema($fqcn, $property, $dateClass) : null;

        // No transformer writes it, so the value goes out as its own JSON form, which the chain reads.
        if ($serialized === null) {
            return $context->convert($clean);
        }

        // One no one can read writes it, and `{}` already admits whatever else the union holds.
        if ($serialized === []) {
            return [];
        }

        return $this->withDateTime($clean, $serialized, $context);
    }

    /**
     * The property's schema with its `DateTimeInterface` members replaced by the shape they serialise
     * to — CONTRIBUTED to the union rather than put in its place, so a `?CarbonImmutable` keeps the
     * `null` the API really sends and a `CarbonImmutable|int` keeps its integer arm. Date-time members
     * collapse to one, since they all serialise identically.
     *
     * @param  array<string, mixed>  $serialized
     * @return array<string, mixed>
     */
    private function withDateTime(DType $clean, array $serialized, SchemaContext $context): array
    {
        if (! $clean instanceof UnionT) {
            return $serialized;
        }

        $members = [];
        $dated = false;
        foreach ($clean->members as $member) {
            if ($member instanceof NullT) {
                continue;
            }

            if ($member instanceof ClassT && DataClassReflector::isDateTime($member->fqcn)) {
                if (! $dated) {
                    $members[] = $serialized;
                    $dated = true;
                }

                continue;
            }

            $members[] = $context->convertMember($member);
        }

        return SchemaUnion::of($members, $clean->containsNull(), $context->representation()->nullable);
    }

    /**
     * The `DateTimeInterface` class the marker-stripped type is, or the first it unions in. Public because the
     * request side asks the same question of the same type, and two answers would be two documents.
     */
    public static function dateClass(DType $clean): ?string
    {
        $members = $clean instanceof UnionT ? $clean->members : [$clean];
        foreach ($members as $member) {
            if ($member instanceof ClassT && DataClassReflector::isDateTime($member->fqcn)) {
                return $member->fqcn;
            }
        }

        return null;
    }

    private function collection(ClassT $type, SchemaContext $context): SchemaResult
    {
        // Spatie's collection generics are `<TKey of array-key, TValue>`, so the item is the LAST arg.
        // Reading typeArgs[0] on `PaginatedDataCollection<int, AuthorData>` documents `{type: integer}`.
        $item = DataClassReflector::collectionValueType($type);
        $leavesOut = $item instanceof ClassT && DataClassReflector::isData($item->fqcn)
            && ($this->isLeavingOut || WrittenWrap::leavesOut($type, $this->published($item->fqcn, $context)) || ($context->atRoot() && $this->lessOnRequest($item->fqcn)));
        if ($leavesOut) {
            $item = WrittenWrap::leavingOut($item);
        }
        $items = $item !== null ? $context->convert($item) : [];

        $written = WrittenWrap::on($type);
        $wrap = $written === null ? $this->wrap->key(null) : $written->key;

        // Always wrapped: the items key IS the wrap key, and the envelope never nests under a second one.
        $kind = $this->reflector->collectionKind($type->fqcn);
        if ($kind === 'length' || $kind === 'cursor') {
            $dataKey = $wrap ?? 'data';

            // The envelope's links/meta are one component per shape; only `data` is per Data class.
            $schema = PaginationParts::hoist(
                $context,
                SpatieDataEnvelope::of($kind, $items, $dataKey),
                SpatieDataEnvelope::parts($kind),
            );

            // One page-of-X component per Data class and kind, so N paginated operations share it. A page this
            // action put under a key of its own is not that page, nor is one whose items leave members out, and
            // it stays on the operation.
            $reference = $leavesOut || $dataKey !== ($this->wrap->key(null) ?? 'data') ? null : PageComponent::reference(
                $context,
                $kind,
                $item instanceof ClassT ? $item->fqcn : null,
                $items,
                $schema,
            );

            return new SchemaResult($reference ?? $schema, 0.9);
        }

        // A plain DataCollection is published as a bare array. At runtime spatie wraps a nested one
        // under the global `data.wrap`; that divergence is reported by {@see NestedCollectionWrap}
        // rather than modelled, for the reason on the class docblock.
        $schema = ['type' => 'array', 'items' => $items];
        $key = $context->atRoot() ? $wrap : null;
        if ($key !== null) {
            $schema = ['type' => 'object', 'properties' => [$key => $schema], 'required' => [$key]];
        }

        return new SchemaResult($schema, 0.9);
    }

    /** Drop spatie `Optional`/`Lazy` markers from a union so only the real type is rendered. */
    public static function stripMarkers(DType $type): DType
    {
        if (! $type instanceof UnionT) {
            return $type;
        }

        return $type->without(static fn (DType $member): bool => $member instanceof ClassT
            && (is_a($member->fqcn, DataClassReflector::OPTIONAL, true) || is_a($member->fqcn, DataClassReflector::LAZY, true)));
    }
}
