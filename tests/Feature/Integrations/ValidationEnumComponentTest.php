<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\BuiltIn\EnumSchema;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Ordering\ExtensionSorter;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Extensions\Validation\DefaultValidationRulesToSchema;
use Docuccino\Core\Extensions\Validation\RuleSet;
use Docuccino\Core\Extensions\Validation\ValidationRule;
use Docuccino\Core\Inference\DType\EnumT;
use Docuccino\Core\Inference\NullTypeEngine;
use Docuccino\Core\Tests\Fixtures\SamplePriority;
use Docuccino\Core\Tests\Fixtures\UnreadableIdentityStatus;
use Docuccino\Core\Tests\Support\StatedTypes;
use Docuccino\Laravel\Integrations\Validation\RuleOrdering;
use Docuccino\Laravel\Integrations\Validation\ValidationIntegration;
use Workbench\App\Enums\WidgetStatus;

/**
 * A request body typed by a validation rule and a response body typed by the same enum are ONE
 * component. The rule and the type chain are different producers reaching the same class, and a
 * generated client should get one named type for it, not one per direction.
 */

/**
 * One field's rules and one converted DType through the SAME converter, so the registry either holds
 * one component for the enum or holds two — which is the whole question.
 *
 * @param  list<array{0: string, 1?: list<string>, 2?: string}>  $rules
 * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>}
 */
function convertRulesBesideType(array $rules, ?EnumT $type = null, RepresentationPolicy $policy = new RepresentationPolicy): array
{
    $registry = new ComponentRegistry;
    // SORTED, as the pipeline builds them: the reflection-rich enum mapper only supersedes the
    // case-names-only one by running earlier, so an unordered chain silently tests the wrong mapper.
    $converter = new SchemaConverter(
        // EnumSchema is registered by the adapter, not by core's mapper set, and only supersedes the
        // case-names-only mapper by running earlier — so the chain is built the way the pipeline
        // builds it, or this tests a mapper the product never reaches.
        (new ExtensionSorter)->sort([new EnumSchema, ...DefaultTypeMappers::all()]),
        new NullTypeEngine,
        $registry,
        $policy,
    );

    $ruleObjects = array_map(
        static fn (array $r): ValidationRule => ValidationRule::of($r[0], $r[1] ?? [], $r[2] ?? null),
        $rules,
    );

    $ordered = (new RuleOrdering)->order(new RuleSet(['f' => $ruleObjects]));
    $schema = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, $converter);

    $fromType = $type === null ? [] : $converter->convert($type);

    return [$schema->schema['properties']['f'], $fromType, $registry->schemas()];
}

it('publishes a request field as a $ref to the same component the type chain uses', function (): void {
    [$field, $fromType, $components] = convertRulesBesideType(
        [['enum', ['draft', 'published', 'archived'], WidgetStatus::class]],
        new EnumT(WidgetStatus::class, ['Draft', 'Published', 'Archived']),
    );

    // The point of the whole change: one component, referenced from both directions.
    expect($field['$ref'])->toBe('#/components/schemas/WidgetStatus')
        ->and($fromType['$ref'])->toBe('#/components/schemas/WidgetStatus')
        ->and(array_keys($components))->toBe(['WidgetStatus']);

    // The component carries the enum's own vocabulary, and the field restates none of it.
    expect($components['WidgetStatus']['enum'])->toBe(['draft', 'published', 'archived'])
        ->and($components['WidgetStatus']['x-enum-varnames'])->toBe(['Draft', 'Published', 'Archived'])
        ->and($field)->not->toHaveKey('enum')
        ->and($field)->not->toHaveKey('type');
});

it('keeps its own values where the rule states fewer cases than the enum has', function (RepresentationPolicy $policy): void {
    // A subset is a narrower domain than the component publishes. Referencing it would tell a consumer
    // the server accepts `published`, which this endpoint rejects — and the sentence the enum states is
    // about that same wider domain, so it is declined on the same grounds rather than sitting over a set
    // it does not describe. What the field DOES keep is the per-VALUE vocabulary, matched by value: a
    // case's name and its prose stay true of the value they land on, which a domain-wide fact does not.
    [$field, , $components] = convertRulesBesideType([['enum', ['draft', 'archived'], WidgetStatus::class]], null, $policy);

    expect($field)->not->toHaveKey('$ref')
        ->and($field)->not->toHaveKey('description')
        ->and($field['enum'])->toBe(['draft', 'archived'])
        ->and($field['x-enum-varnames'])->toBe(['Draft', 'Archived'])
        ->and($components)->toBe([]);
})->with([
    'components on' => new RepresentationPolicy,
    // The same answer with no component to point at either way, so the row records a decision about the
    // DOMAIN rather than one about hoisting.
    'components off' => new RepresentationPolicy(enumComponents: false),
]);

it('composes a nullable reference rather than constraining it with a type', function (): void {
    [$field] = convertRulesBesideType([
        ['nullable'],
        ['enum', ['draft', 'published', 'archived'], WidgetStatus::class],
    ]);

    // A `$ref` cannot carry `null`, and `type: [string, null]` beside one would narrow the reference
    // instead of widening it — admitting no value at all.
    expect($field['anyOf'])->toBe([
        ['$ref' => '#/components/schemas/WidgetStatus'],
        ['type' => 'null'],
    ])->and($field)->not->toHaveKey('$ref')
        ->and($field)->not->toHaveKey('type');
});

it('restores the inline set when the document turns enum components off', function (): void {
    [$field, , $components] = convertRulesBesideType(
        [['enum', ['draft', 'published', 'archived'], WidgetStatus::class]],
        null,
        new RepresentationPolicy(enumComponents: false),
    );

    // The sentence too. With no component anywhere, the field is the only place the enum's own
    // description can be published — and a document that dropped it here would say less about one enum
    // under one policy than it says about the same enum under the other, which is the whole point of
    // there being one body for it.
    expect($field)->not->toHaveKey('$ref')
        ->and($field['enum'])->toBe(['draft', 'published', 'archived'])
        ->and($field['x-enum-varnames'])->toBe(['Draft', 'Published', 'Archived'])
        ->and($field['description'])->toBe('Where a widget stands in its publication lifecycle.')
        ->and($components)->toBe([]);
});

it('keeps the facts about this field beside the reference', function (): void {
    [$field] = convertRulesBesideType([
        ['enum', ['draft', 'published', 'archived'], WidgetStatus::class],
        ['description', ['Where the widget is in its lifecycle.']],
    ]);

    // The component says what the value IS; a description says what this field means by it, and rides
    // alongside as a sibling — which is the shape a property of that type already publishes.
    expect($field['$ref'])->toBe('#/components/schemas/WidgetStatus')
        ->and($field['description'])->toBe('Where the widget is in its lifecycle.');
});

it('states what this field means after what the value is, where there is one slot for both', function (): void {
    // Inline there is no component to hold the type's sentence, so the two facts the $ref form keeps
    // apart share the field's one `description` — the type's first, then this field's, appended as an
    // authored description is appended to any note an earlier rule left. Nothing is dropped to make room.
    [$field] = convertRulesBesideType(
        [
            ['enum', ['draft', 'published', 'archived'], WidgetStatus::class],
            ['description', ['Where the widget is in its lifecycle.']],
        ],
        null,
        new RepresentationPolicy(enumComponents: false),
    );

    expect($field['description'])
        ->toBe('Where a widget stands in its publication lifecycle. Where the widget is in its lifecycle.');
});

it('publishes the enum\'s own sentence whichever producer reached it', function (): void {
    // Each producer into a registry of its OWN. A registry reuses a component by IDENTITY, so two
    // producers disagreeing about one enum would be settled silently by whichever registered first —
    // and every row above, which shares one registry, would still pass. The rule the two owe each
    // other: one enum is one described type, so the body a validation rule publishes for a class and
    // the body the type chain publishes for it are the same body, description included.
    [, , $fromRule] = convertRulesBesideType([['enum', ['draft', 'published', 'archived'], WidgetStatus::class]]);
    [, , $fromType] = convertRulesBesideType([['string']], new EnumT(WidgetStatus::class, ['Draft', 'Published', 'Archived']));

    expect($fromRule['WidgetStatus']['description'])->toBe('Where a widget stands in its publication lifecycle.')
        ->and($fromRule)->toBe($fromType);
});

it('asks for an enum\'s name and identity only where the rule publishes the whole of it', function (): void {
    // Both are broken on this enum. A rule listing some of its cases never needs them, so it neither fails nor
    // reports; one publishing the whole set inline reports each; one minting the component fails.
    $reported = static function (array $values, bool $components): array {
        $registry = new ComponentRegistry;
        (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert(
            new RuleSet(['f' => [ValidationRule::of('enum', $values, UnreadableIdentityStatus::class)]]),
            new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, $registry, new RepresentationPolicy(enumComponents: $components)),
        );

        return array_map(static fn (Diagnostic $d): string => $d->message, $registry->diagnostics());
    };

    expect($reported(['draft'], true))->toBe([])
        ->and($reported(['draft'], false))->toBe([])
        ->and($reported(['draft', 'live'], false))->toBe([
            'The #[SchemaName] on '.UnreadableIdentityStatus::class.' could not be instantiated and was ignored.',
            'The #[SchemaId] on '.UnreadableIdentityStatus::class.' could not be instantiated and was ignored.',
        ])
        ->and(static fn () => $reported(['draft', 'live'], true))->toThrow(TypeError::class);
});

it('reads false as the zero case of an int-backed enum, and as no case of another', function (string $enum, array $published): void {
    [$field] = convertRulesBesideType([['boolean'], ['enum', ['0', '1'], $enum]]);

    expect($field['enum'])->toBe($published);
})->with([
    'int-backed' => [SamplePriority::class, [false, true]],
    'string-backed' => [WidgetStatus::class, [true]],
    'not an enum here' => ['App\\Nope\\Missing', [true]],
]);

it('publishes an enum rule from what the lookup says, without PHP knowing the type', function (array $before, array $values, array $expected): void {
    $field = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert(
        new RuleSet(['f' => [...array_map(ValidationRule::of(...), $before), ValidationRule::of('enum', $values, StatedTypes::ENUM)]]),
        new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, new ComponentRegistry, new RepresentationPolicy, types: new StatedTypes),
    )->schema['properties']['f'];

    expect(array_intersect_key($field, $expected))->toEqual($expected);
})->with([
    'every case' => [[], ['0', '1'], ['$ref' => '#/components/schemas/InvoiceStatus']],
    'one case, named by it' => [[], ['1'], ['enum' => [1], 'x-enum-varnames' => ['Settled'], 'x-enum-descriptions' => ['Paid in full.']]],
    'as booleans, which only an int-backed enum reads false from' => [['boolean'], ['0', '1'], ['enum' => [false, true]]],
]);
