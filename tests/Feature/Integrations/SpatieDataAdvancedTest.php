<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\BuiltIn\EnumSchema;
use Docuccino\Core\Extensions\Context\AttributeSet;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Context\RouteDescriptor;
use Docuccino\Core\Extensions\ResolvedExtensions;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Inference\ActionRef;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\EnumT;
use Docuccino\Core\Inference\DType\ListT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Laravel\Integrations\SpatieData\DataClassReflector;
use Docuccino\Laravel\Integrations\SpatieData\DataRequestExtension;
use Docuccino\Laravel\Integrations\SpatieData\DataSchema;
use Docuccino\Laravel\Integrations\SpatieData\DataValidationRules;
use Docuccino\Laravel\Integrations\Validation\ValidationIntegration;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AccountData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AccountStatus;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AddressData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\ContainerShapeData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\ExampleTypesData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\InheritedKeysData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\KebabCasedData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\MappedDescendantData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\PinnedRuleData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\ProfileResource;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\RequestExclusionData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\SaveAnswersData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\ScreamingDescendantData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\ScreamingMappedController;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\ScreamingMappedData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\ScreamingNameMapper;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\TagData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\TimestampData;

/**
 * The harder spatie surfaces — class-level/mapper-class mapping, dates, enums, nested request recursion,
 * defaults, #[Computed]/#[Rule]/#[DataCollectionOf] and the BaseData trigger — over idiomatic fixtures.
 * The attribute facts come from real reflection; a stub engine scripts the property types, since the
 * analyzer's return-type work is proven out-of-process.
 */
function accountEngine(): StubTypeEngine
{
    return new StubTypeEngine(classes: [
        AccountData::class => new ClassMetadata(AccountData::class, [
            new PropertyMetadata('displayName', ScalarT::string()),
            new PropertyMetadata('createdAt', new ClassT(DateTimeImmutable::class)),
            new PropertyMetadata('status', new EnumT(AccountStatus::class, ['Active', 'Suspended'])),
            new PropertyMetadata('code', ScalarT::string()),
            new PropertyMetadata('address', new ClassT(AddressData::class)),
            new PropertyMetadata('tags', new ClassT(DataClassReflector::DATA_COLLECTION)),
            new PropertyMetadata('summary', ScalarT::string()),
            new PropertyMetadata('country', ScalarT::string()),
        ]),
        AddressData::class => new ClassMetadata(AddressData::class, [
            new PropertyMetadata('city', ScalarT::string()),
            new PropertyMetadata('postcode', ScalarT::string()),
        ]),
        TagData::class => new ClassMetadata(TagData::class, [
            new PropertyMetadata('label', ScalarT::string()),
        ]),
    ]);
}

it('applies every built-in name mapper, degrading an unknown mapper', function (?string $mapper, string $expected): void {
    expect(DataClassReflector::mapWithMapper((string) $mapper, 'displayName'))->toBe($mapper === null ? null : $expected);
})->with([
    'snake' => ['Spatie\\LaravelData\\Mappers\\SnakeCaseMapper', 'display_name'],
    'camel' => ['Spatie\\LaravelData\\Mappers\\CamelCaseMapper', 'displayName'],
    'studly' => ['Spatie\\LaravelData\\Mappers\\StudlyCaseMapper', 'DisplayName'],
    'kebab' => ['Spatie\\LaravelData\\Mappers\\KebabCaseMapper', 'display-name'],
    'lower' => ['Spatie\\LaravelData\\Mappers\\LowerCaseMapper', 'displayname'],
    'upper' => ['Spatie\\LaravelData\\Mappers\\UpperCaseMapper', 'DISPLAYNAME'],
]);

it('returns null for an unrecognised mapper class or a non-class value', function (): void {
    expect(DataClassReflector::mapWithMapper('App\\Mappers\\CustomMapper', 'displayName'))->toBeNull()
        ->and(DataClassReflector::mapWithMapper('not_a_class', 'displayName'))->toBeNull();
});

it('keys a kebab-mapped Data class the way spatie keys it', function (): void {
    $reflector = new DataClassReflector;

    expect($reflector->outputName(KebabCasedData::class, 'displayName'))->toBe('display-name')
        ->and($reflector->inputName(KebabCasedData::class, 'userName'))->toBe('user-name');
})->skip(
    ! class_exists('Spatie\\LaravelData\\Mappers\\KebabCaseMapper'),
    'KebabCaseMapper arrived in spatie/laravel-data 4.18; on an older install the attribute names no mapper.',
);

it('documents an application-defined mapper unmapped rather than guessing its transform', function (): void {
    // A mapper of the application's own is legitimate and unreadable — nothing static says what
    // `map()` returns. The property name is the honest answer, and the diagnostic below is where the
    // author hears about it.
    $reflector = new DataClassReflector;

    expect($reflector->outputName(ScreamingMappedData::class, 'displayName'))->toBe('displayName')
        ->and($reflector->inputName(ScreamingMappedData::class, 'displayName'))->toBe('displayName')
        ->and($reflector->unreadMapper(ScreamingMappedData::class, 'displayName', input: false))->toBe(ScreamingNameMapper::class);
});

it('keys a mapper name the installed package does not ship as the literal it is', function (): void {
    // spatie only treats a string as a mapper when the class exists; otherwise it keys the property
    // with the string verbatim. A mapper from a release the application has not upgraded to is
    // therefore a literal, and publishing its transform would be this version's dialect, not the
    // running one's.
    expect((new DataClassReflector)->outputName(ScreamingMappedData::class, 'userName'))
        ->toBe('Spatie\\LaravelData\\Mappers\\NotShippedYetMapper');
});

it('raises one diagnostic naming the Data class and the mapper it could not read', function (): void {
    $context = new RouteContext(
        route: new RouteDescriptor(['POST'], 'api/custom-mapped'),
        actionRef: new ActionRef('', ScreamingMappedController::class, 'store'),
        attributes: new AttributeSet,
        engine: new StubTypeEngine(classes: [
            ScreamingMappedData::class => new ClassMetadata(ScreamingMappedData::class, [
                new PropertyMetadata('displayName', ScalarT::string()),
                new PropertyMetadata('userName', ScalarT::string()),
            ]),
        ]),
        document: new DocumentConfig('default', []),
        extensions: new ResolvedExtensions(
            typeToSchema: DefaultTypeMappers::all(),
            ruleTransformers: ValidationIntegration::transformers(),
        ),
    );

    (new DataRequestExtension)->handle(new OperationDraft, $context);

    $diagnostics = diagnosticsCoded($context->components->diagnostics(), 'spatie-data.unknown-mapper');

    expect($diagnostics)->toHaveCount(1)
        ->and($diagnostics[0]->severity)->toBe(Severity::Info)
        ->and($diagnostics[0]->message)->toContain(ScreamingMappedData::class)
        ->and($diagnostics[0]->message)->toContain(ScreamingNameMapper::class)
        // The names this recovery came back with, not the ones the body ends up published under: a
        // #[BodyParameter] writes those at a layer above this one
        // (docs/design/defect-classes.md §"A diagnostic that asserts an outcome it never reads").
        ->and($diagnostics[0]->message)->toEndWith('so the names recovered for its properties are the properties\' own, unmapped.')
        ->and($diagnostics[0]->message)->not->toContain('documented');
});

it('renames every key through a class-level mapper (input and output)', function (): void {
    $reflector = new DataClassReflector;

    expect($reflector->outputName(AccountData::class, 'displayName'))->toBe('display_name')
        ->and($reflector->inputName(AccountData::class, 'createdAt'))->toBe('created_at')
        ->and($reflector->outputName(AccountData::class, 'code'))->toBe('code');
});

/*
 * A class-level map attribute is resolved from the CONCRETE class and every ancestor above it, which is
 * neither of the two single classes a reading might ask. The oracles below are what say so: whichever
 * half of the hierarchy holds the attribute, spatie sends one key and the document must publish it.
 */

it('keys a subclass by the whole parent chain, whichever half of it holds the mapper', function (string $fqcn, string $property, string $key): void {
    $reflector = new DataClassReflector;

    expect($reflector->outputName($fqcn, $property))->toBe($key)
        ->and($reflector->inputName($fqcn, $property))->toBe($key);
})->with([
    // The mapper is on the leaf and the property comes from the base. Asking the property's DECLARING
    // class finds no attribute there and publishes `displayName`, a key no request or response carries.
    'a mapper on the subclass renaming an inherited property' => [InheritedKeysData::class, 'displayName', 'display_name'],
    // And the other way round: the attribute is on the base, so a reading that stops at the leaf misses it.
    'a mapper on the base renaming the subclass\'s own property' => [MappedDescendantData::class, 'displayName', 'display_name'],
]);

it('pins that laravel-data keys a subclass from the whole parent chain', function (): void {
    // The contract the two rows above are held to. spatie's attribute collection starts at the class
    // being resolved and walks getParentClass(), so neither end of the hierarchy is where the answer
    // lives — only the chain is.
    bootLaravelData(null);

    expect((new InheritedKeysData('Ada'))->toArray())->toBe(['display_name' => 'Ada'])
        ->and((new MappedDescendantData('Ada'))->toArray())->toBe(['display_name' => 'Ada']);
});

it('reports an unreadable mapper inherited from a base, and keys past it by the property name', function (): void {
    // The same chain, degrading arm. An application's own mapper fixed on a shared base is the natural
    // place to write one, and a read stopping at the subclass leaves the keys silently wrong: no rename
    // in the document, no diagnostic, and something else entirely on the wire.
    $reflector = new DataClassReflector;

    expect($reflector->outputName(ScreamingDescendantData::class, 'displayName'))->toBe('displayName')
        ->and($reflector->unreadMapper(ScreamingDescendantData::class, 'displayName', input: false))->toBe(ScreamingNameMapper::class);
});

it('pins that an inherited application mapper really does rename the subclass\'s keys', function (): void {
    bootLaravelData(null);

    expect((new ScreamingDescendantData('Ada'))->toArray())->toBe(['DISPLAYNAME!' => 'Ada']);
});

it('recognises a spatie Resource via the BaseData interface', function (): void {
    expect(DataClassReflector::isData(ProfileResource::class))->toBeTrue();
});

it('reflects the new attribute facts off the real class', function (): void {
    $reflector = new DataClassReflector;

    expect($reflector->isExcludedFromRequest(AccountData::class, 'summary'))->toBeTrue()
        ->and($reflector->isExcludedFromRequest(AccountData::class, 'displayName'))->toBeFalse()
        ->and($reflector->propertyDefault(AccountData::class, 'country'))->toBe(['hasDefault' => true, 'value' => 'GB'])
        ->and($reflector->propertyDefault(AccountData::class, 'displayName')['hasDefault'])->toBeFalse()
        ->and($reflector->dataCollectionOf(AccountData::class, 'tags'))->toBe(TagData::class)
        ->and($reflector->attributeRules(AccountData::class, 'code')[0])->toBe(['max:5'])
        // laravel-data validates an `#[Enum]` with the framework's `Enum` rule, so that object is what it
        // hands over, read as `Rule::enum()` is, and no token stands for it.
        ->and($reflector->attributeRules(AccountData::class, 'status')[0])->toBe([])
        ->and($reflector->attributeRules(AccountData::class, 'status')[1])->toEqual([new Illuminate\Validation\Rules\Enum(AccountStatus::class)]);
});

it('separates having a default from having a documentable one', function (): void {
    // The two questions the one call answers: a defaulted property is never REQUIRED, whatever the
    // default is, while only a scalar default is a `default` keyword. Conflating them made
    // `$touched_fields = []` a required request property.
    $reflector = new DataClassReflector;

    expect($reflector->propertyDefault(SaveAnswersData::class, 'touched_fields'))
        ->toBe(['hasDefault' => true, 'value' => null])
        ->and($reflector->propertyDefault(ContainerShapeData::class, 'extras')['hasDefault'])->toBeTrue()
        ->and($reflector->propertyDefault(ContainerShapeData::class, 'extras')['value'])->toBeNull()
        // A property with no default at all is unchanged.
        ->and($reflector->propertyDefault(SaveAnswersData::class, 'zone_key'))
        ->toBe(['hasDefault' => false, 'value' => null]);
});

it('silently drops an object-valued #[Rule(new …)] but recovers the string form', function (): void {
    $reflector = new DataClassReflector;

    // A custom rule object can't be recovered statically, so no tokens — the field keeps its type.
    expect($reflector->attributeRules(PinnedRuleData::class, 'label')[0])->toBe([])
        // The string escape-hatch form still lands.
        ->and($reflector->attributeRules(PinnedRuleData::class, 'code')[0])->toBe(['max:5']);
});

it('documents a WithCast DateTimeInterfaceCast format:U property as the string the transformer writes', function (): void {
    $components = new ComponentRegistry;
    $engine = new StubTypeEngine(classes: [
        TimestampData::class => new ClassMetadata(TimestampData::class, [
            new PropertyMetadata('expiresAt', new ClassT('DateTimeImmutable')),
            new PropertyMetadata('createdAt', new ClassT('DateTimeImmutable')),
        ]),
    ]);
    (new SchemaConverter([new DataSchema, ...DefaultTypeMappers::all()], $engine, $components))->toSchema(new ClassT(TimestampData::class));

    $properties = $components->schemas()['TimestampData']['properties'];

    // A cast only reads input. laravel-data writes both with its date transformer, which formats with
    // `data.date_format` and never consults the cast, so the two publish alike.
    expect($properties['expiresAt'])->toBe(['type' => 'string', 'format' => 'date-time'])
        ->and($properties['createdAt'])->toBe(['type' => 'string', 'format' => 'date-time']);

    // The reflector still reads the cast straight off the attribute, for the request side.
    expect((new DataClassReflector)->propertyCast(TimestampData::class, 'expiresAt'))
        ->toBe(['class' => 'Spatie\\LaravelData\\Casts\\DateTimeInterfaceCast', 'arguments' => ['format' => 'U']])
        ->and((new DataClassReflector)->propertyCast(TimestampData::class, 'createdAt'))->toBeNull();
});

it('excludes route-parameter and explicitly request-hidden properties, but not output-#[Hidden] ones', function (): void {
    $reflector = new DataClassReflector;

    // A plain body field is sendable.
    expect($reflector->isExcludedFromRequest(RequestExclusionData::class, 'name'))->toBeFalse()
        // #[FromRouteParameter] comes from the binding, not the body.
        ->and($reflector->isExcludedFromRequest(RequestExclusionData::class, 'id'))->toBeTrue()
        // #[HiddenFromRequest] explicitly drops the field from the request body.
        ->and($reflector->isExcludedFromRequest(RequestExclusionData::class, 'internalToken'))->toBeTrue()
        // #[Hidden] hides from output only; the field stays sendable. Surfacing it is the leakage lint's
        // job, so #[Hidden] mustn't quietly remove it from the request.
        ->and($reflector->isExcludedFromRequest(RequestExclusionData::class, 'secret'))->toBeFalse();
});

it('recovers request rules: enum values, defaults, computed exclusion, and nested recursion', function (): void {
    $engine = accountEngine();
    $ruleSet = (new DataValidationRules)->build(AccountData::class, $engine->classMetadata(new ClassRef(AccountData::class)), $engine);

    $names = static fn (string $field): array => array_map(static fn ($r): string => $r->name, $ruleSet->fields[$field] ?? []);

    // #[Computed] summary is excluded entirely.
    expect($ruleSet->fields)->not->toHaveKey('summary');
    // Class-level snake_case mapper renames the input keys.
    expect($ruleSet->fields)->toHaveKeys(['display_name', 'created_at', 'status', 'code', 'country']);
    // An enum property becomes an `enum` rule carrying the backing values.
    $statusEnum = collect($ruleSet->fields['status'])->firstWhere('name', 'enum');
    expect($statusEnum?->parameters)->toBe(['active', 'suspended']);
    // Defaulted `country` is optional (sometimes), not required.
    expect($names('country'))->toContain('sometimes')->not->toContain('required');
    // #[Rule('max:5')] escape hatch parsed as a real max rule.
    $codeMax = collect($ruleSet->fields['code'])->firstWhere('name', 'max');
    expect($codeMax?->parameter(0))->toBe('5');
    // Nested AddressData recurses into dotted rules.
    expect($ruleSet->fields)->toHaveKeys(['address.city', 'address.postcode'])
        ->and($names('address.city'))->toContain('required')->toContain('string');
    // #[DataCollectionOf(TagData)] recurses under the wildcard.
    expect($ruleSet->fields)->toHaveKey('tags.*.label');
});

it('renders dates, enums, defaults, and collection items in the output schema', function (): void {
    $components = new ComponentRegistry;
    $converter = new SchemaConverter([new DataSchema(dateFormat: 'Y-m-d\TH:i:sP'), ...DefaultTypeMappers::all()], accountEngine(), $components);
    $converter->toSchema(new ClassT(AccountData::class));

    $account = $components->schemas()['AccountData'];
    $props = $account['properties'];

    // DateTimeInterface becomes a formatted string, not a bare object; DATE_ATOM is a date-time.
    expect($props['created_at'])->toBe(['type' => 'string', 'format' => 'date-time']);
    // #[DataCollectionOf] becomes an array of the item schema.
    expect($props['tags']['type'])->toBe('array')
        ->and($props['tags']['items'])->toHaveKey('$ref');
    // Constructor default surfaced as the schema default.
    expect($props['country']['default'] ?? null)->toBe('GB');
    // #[Computed] summary is output; the enum is a hoisted enum schema $ref or inline enum.
    expect($account['properties'])->toHaveKey('status');
});

it('maps a date-only data.date_format to the date format', function (): void {
    $components = new ComponentRegistry;
    $converter = new SchemaConverter([new DataSchema(dateFormat: 'Y-m-d'), ...DefaultTypeMappers::all()], accountEngine(), $components);
    $converter->toSchema(new ClassT(AccountData::class));

    expect($components->schemas()['AccountData']['properties']['created_at'])->toBe(['type' => 'string', 'format' => 'date']);
});

/**
 * The `@example` a property's docblock states, as the schema beside it has to carry it. A tag holds text
 * and nothing else, so `@example false` reaches the mapper as the string `"false"`; the mirror below is
 * that verbatim, which is exactly what the real engine hands over.
 */
function exampleTypesEngine(): StubTypeEngine
{
    return new StubTypeEngine(classes: [
        ExampleTypesData::class => new ClassMetadata(ExampleTypesData::class, [
            new PropertyMetadata('sso_required', ScalarT::bool(), 'Whether the team must sign in through SSO.', 'false'),
            new PropertyMetadata('seats', ScalarT::int(), null, '7'),
            new PropertyMetadata('utilisation', ScalarT::float(), null, '0.25'),
            new PropertyMetadata('permissions', new ListT(ScalarT::string()), null, '["listing.view", "listing.create"]'),
            new PropertyMetadata('slug', ScalarT::string(), null, 'acme'),
            new PropertyMetadata('retention_days', new UnionT([ScalarT::int(), new NullT]), null, 'null'),
            new PropertyMetadata('standing', new UnionT([new EnumT(AccountStatus::class, ['Active', 'Suspended']), new NullT]), null, 'null'),
            new PropertyMetadata('renewal_seats', ScalarT::int(), null, 'n/a'),
        ]),
    ]);
}

/** @return array{0: array<string, mixed>, 1: list<string>} */
function exampleTypesComponent(): array
{
    $components = new ComponentRegistry;
    $converter = new SchemaConverter([new DataSchema, new EnumSchema, ...DefaultTypeMappers::all()], exampleTypesEngine(), $components);
    $converter->toSchema(new ClassT(ExampleTypesData::class));

    /** @var array<string, mixed> $properties */
    $properties = $components->schemas()['ExampleTypesData']['properties'];

    return [$properties, array_map(static fn ($d): string => $d->code, $components->diagnostics())];
}

it('publishes a docblock example as the JSON type the schema beside it declares', function (string $property, mixed $example): void {
    [$props] = exampleTypesComponent();

    /** @var array<string, mixed> $schema */
    $schema = $props[$property];

    // `??` would read a published `null` example as no example at all, which is the one case here that
    // has to be told apart from absence.
    expect(array_key_exists('example', $schema))->toBeTrue()
        ->and($schema['example'])->toBe($example);
})->with([
    // The pair that made the defect visible: `default: false` was typed and `example: "false"` was not,
    // so one node claimed a boolean and illustrated it with a string.
    'a boolean' => ['sso_required', false],
    'an integer' => ['seats', 7],
    'a number' => ['utilisation', 0.25],
    'an array, from its JSON literal' => ['permissions', ['listing.view', 'listing.create']],
    // A string type keeps the author's text exactly as written — there is nothing to read it as.
    'a string' => ['slug', 'acme'],
    // `integer|null`: the union is read most specific first, so `null` is the null and not the word.
    'a nullable integer' => ['retention_days', null],
    // A nullable enum is `anyOf: [{$ref}, {type: null}]`, with no `type` of its own; read against the
    // branches, `null` is the null the second one admits, where the word `null` is no case of the enum.
    'a nullable backed enum' => ['standing', null],
]);

it('makes a property carrying both a default and an example agree with itself', function (): void {
    // Same node, two provenances — the constructor default through reflection, the example through the
    // docblock. Before they were read the same way this node said `type: boolean, default: false,
    // example: "false"`, and a consumer copying the example would have sent a string.
    [$props] = exampleTypesComponent();

    // The order here is the mapper's insertion order, not the document's: the canonicalizer emits a
    // schema's keywords in one fixed template order whatever order they were written in, which is why
    // moving the example read to the shared docblock layer left every golden byte-identical.
    expect($props['sso_required'])->toBe([
        'type' => 'boolean',
        'description' => 'Whether the team must sign in through SSO.',
        'default' => false,
        'example' => false,
    ]);
});

it('publishes no example it cannot read, and says which property and type', function (): void {
    // `@example n/a` on an `int`. A wrong example is the one part of the document a consumer copies, so
    // dropping it is the honest answer — and the author hears where to go and what to change.
    [$props, $codes] = exampleTypesComponent();

    expect($props['renewal_seats'])->not->toHaveKey('example')
        ->and($codes)->toBe(['docblock.example-untypable']);
});
