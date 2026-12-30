<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Laravel\Integrations\SpatieData\DataClassReflector;
use Docuccino\Laravel\Integrations\SpatieData\DataSchema;
use Docuccino\Laravel\Integrations\SpatieData\WrapResolver;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AuthorData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\CamelCasedData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\CustomMappedData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\DirectionallyMappedData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\HelperContextProblemData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\LiteralNamedData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\NestedTransformDisabledData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\NestedUnwrappedData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\OwnResponseProblemData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\PlainCasedData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\ProblemDocumentData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\ReversedNameMapper;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\WrappedData;
use Illuminate\Routing\Router;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;
use Spatie\LaravelData\Mappers\StudlyCaseMapper;
use Spatie\LaravelData\Support\DataConfig;
use Workbench\App\Http\Controllers\FormController;

/**
 * The remaining spatie/laravel-data surface: response wrapping (class `defaultWrap()` beats global
 * `config('data.wrap')` beats none, plus the paginated no-double-wrap), the
 * `include`/`exclude`/`only`/`except` request query-string partials, and the whole-class default
 * name-mapping strategy threaded into input and output keys. The static `rules()` override's recovery
 * half is proven against the real engine in RealEngineIntegrationsTest.
 */
function waveDEngine(): StubTypeEngine
{
    return new StubTypeEngine(classes: [
        WrappedData::class => new ClassMetadata(WrappedData::class, [
            new PropertyMetadata('id', ScalarT::int()),
            new PropertyMetadata('name', ScalarT::string()),
        ]),
        AuthorData::class => new ClassMetadata(AuthorData::class, [
            new PropertyMetadata('name', ScalarT::string()),
            new PropertyMetadata('email', ScalarT::string()),
        ]),
        OwnResponseProblemData::class => new ClassMetadata(OwnResponseProblemData::class, [
            new PropertyMetadata('type', ScalarT::string()),
            new PropertyMetadata('status', ScalarT::int()),
        ]),
        NestedUnwrappedData::class => new ClassMetadata(NestedUnwrappedData::class, [
            new PropertyMetadata('id', ScalarT::int()),
        ]),
        NestedTransformDisabledData::class => new ClassMetadata(NestedTransformDisabledData::class, [
            new PropertyMetadata('id', ScalarT::int()),
        ]),
        HelperContextProblemData::class => new ClassMetadata(HelperContextProblemData::class, [
            new PropertyMetadata('type', ScalarT::string()),
            new PropertyMetadata('status', ScalarT::int()),
        ]),
    ]);
}

/**
 * Convert a type at the response root (depth 1) through a DataSchema carrying the given wrap resolver.
 */
function convertWithWrap(ClassT $type, WrapResolver $wrap): array
{
    $components = new ComponentRegistry;
    $converter = new SchemaConverter([new DataSchema(wrap: $wrap), ...DefaultTypeMappers::all()], waveDEngine(), $components);

    return ['root' => $converter->toSchema($type)->schema, 'components' => $components, 'converter' => $converter];
}

// Wrapping — precedence + non-double-wrap.

it('wraps a top-level Data object under the class defaultWrap() key', function (): void {
    // defaultWrap() → 'record' wins even with a global 'data' configured (WrapType::Defined).
    $result = convertWithWrap(new ClassT(WrappedData::class), new WrapResolver('data'));

    expect($result['root'])->toBe([
        'type' => 'object',
        'properties' => ['record' => ['$ref' => '#/components/schemas/Wrapped']],
        'required' => ['record'],
    ]);
    // The hoisted component itself stays unwrapped so a shared/nested $ref never carries the envelope.
    expect(array_keys($result['components']->schemas()['Wrapped']['properties']))->toBe(['id', 'name']);
});

it('wraps a top-level Data object under the global config key when there is no defaultWrap()', function (): void {
    $result = convertWithWrap(new ClassT(AuthorData::class), new WrapResolver('data'));

    expect($result['root'])->toBe([
        'type' => 'object',
        'properties' => ['data' => ['$ref' => '#/components/schemas/AuthorData']],
        'required' => ['data'],
    ]);
});

it('leaves a Data object that renders through withoutWrapping() unwrapped, whatever the global config', function (): void {
    // An RFC 9457 problem document has to sit at the root, so a globally-wrapped app strips the envelope
    // for it. Documenting the global 'data' key over the top would describe a body the class removes.
    $result = convertWithWrap(new ClassT(ProblemDocumentData::class), new WrapResolver('data'));

    // With the global wrap applied the root would be `{properties: {data: …}, required: [data]}`.
    expect($result['root']['properties']['data'] ?? null)->toBeNull()
        ->and($result['root']['required'] ?? [])->not->toContain('data');
});

it('leaves a Data object that disables wrapping on the transformation unwrapped too', function (): void {
    // The other spelling: a class that writes its own response and passes
    // `withWrapExecutionType(WrapExecutionType::Disabled)` to transform(). Same fact, different API.
    $result = convertWithWrap(new ClassT(OwnResponseProblemData::class), new WrapResolver('data'));

    expect($result['root']['properties']['data'] ?? null)->toBeNull()
        ->and($result['root']['required'] ?? [])->not->toContain('data');
});

it('still wraps a class that only unwraps a nested collection', function (): void {
    // `$this->authors->withoutWrapping()` is about the collection, not this class's root — reading it as
    // self-unwrapping would silently delete the envelope from a body that really has one.
    $result = convertWithWrap(new ClassT(NestedUnwrappedData::class), new WrapResolver('data'));

    expect(array_keys($result['root']['properties'] ?? []))->toBe(['data'])
        ->and($result['root']['required'] ?? [])->toContain('data');
});

it('still wraps a class that only disables wrapping on a nested transformation', function (): void {
    // The transformation-context spelling of the row above, and the one a bare `WrapExecutionType`
    // sighting got wrong. Spatie hands a `WrapExecutionType` to the transformation it is given and to
    // no other: the root's envelope comes from the root's own `Wrap` under the context `toResponse()`
    // built, which this class never touches. So the server really does send `{"data": …}` here, and a
    // document that omitted it would have a generated client reading `response.id` off a body whose
    // id is at `response.data.id` — a failure at runtime, not at compile time.
    $result = convertWithWrap(new ClassT(NestedTransformDisabledData::class), new WrapResolver('data'));

    expect(array_keys($result['root']['properties'] ?? []))->toBe(['data'])
        ->and($result['root']['required'] ?? [])->toContain('data');
});

it('keeps the configured envelope and says so where it cannot tell whose wrapping was disabled', function (): void {
    // Here spatie really does unwrap, through a hop the static read cannot follow. Both answers would
    // be a lie of the same size, so the envelope falls to what the configuration says the framework
    // does to every root Data response — the half that WAS read — and the half that was not reaches
    // the author as a diagnostic rather than as a quiet guess.
    $result = convertWithWrap(new ClassT(HelperContextProblemData::class), new WrapResolver('data'));

    expect(array_keys($result['root']['properties'] ?? []))->toBe(['data']);

    $codes = array_map(static fn ($d): string => $d->code, $result['components']->diagnostics());
    expect($codes)->toContain('spatie-data.root-wrap-unsettled');
});

it('says nothing about a wrap it settled', function (): void {
    // The other count: the classes the read CAN attribute must stay quiet, or the channel trains
    // people to ignore it.
    foreach ([ProblemDocumentData::class, OwnResponseProblemData::class, NestedUnwrappedData::class, NestedTransformDisabledData::class, AuthorData::class] as $fqcn) {
        $result = convertWithWrap(new ClassT($fqcn), new WrapResolver('data'));

        $codes = array_map(static fn ($d): string => $d->code, $result['components']->diagnostics());
        expect($codes)->not->toContain('spatie-data.root-wrap-unsettled');
    }
});

it('leaves a top-level Data object unwrapped when neither defaultWrap() nor global config is set', function (): void {
    $result = convertWithWrap(new ClassT(AuthorData::class), new WrapResolver);

    expect($result['root'])->toBe(['$ref' => '#/components/schemas/AuthorData']);
});

it('does not wrap a nested Data property (only the response root is wrapped)', function (): void {
    // With a global wrap the root is wrapped, but AuthorData appearing as a nested property inside
    // another component isn't — its component body stays flat.
    $result = convertWithWrap(new ClassT(AuthorData::class), new WrapResolver('data'));

    // The AuthorData component (a would-be nested shape) has no wrap key baked into its body.
    expect($result['components']->schemas()['AuthorData']['properties'])->toHaveKeys(['name', 'email'])
        ->and($result['components']->schemas()['AuthorData']['properties'])->not->toHaveKey('data');
});

it('uses the wrap key as the paginated envelope items key without double-wrapping', function (string $wrap, string $expectedItemsKey): void {
    $result = convertWithWrap(
        new ClassT('Spatie\\LaravelData\\PaginatedDataCollection', [ScalarT::int(), new ClassT(AuthorData::class)]),
        new WrapResolver($wrap),
    );

    // The envelope is {itemsKey, links, meta}: the wrap key becomes the items key rather than an outer
    // wrap around the whole {data,links,meta} shape (spatie's PaginatedCollectionIsAlwaysWrapped). It is
    // a component of its own, so the wrap key is read off the page schema rather than off the root.
    [, $page] = convertedComponent($result['converter'], $result['root']);

    expect(array_keys($page['properties']))->toBe([$expectedItemsKey, 'links', 'meta'])
        ->and($page['required'])->toBe([$expectedItemsKey, 'links', 'meta'])
        ->and($page['properties'][$expectedItemsKey]['type'])->toBe('array')
        ->and($page['properties'][$expectedItemsKey]['items'])->toHaveKey('$ref');
})->with([
    'default data key' => ['data', 'data'],
    'custom global key' => ['records', 'records'],
]);

it('defaults the paginated envelope items key to data when no wrap is configured', function (): void {
    $result = convertWithWrap(
        new ClassT('Spatie\\LaravelData\\CursorPaginatedDataCollection', [ScalarT::int(), new ClassT(AuthorData::class)]),
        new WrapResolver,
    );

    [, $page] = convertedComponent($result['converter'], $result['root']);

    expect(array_keys($page['properties']))->toBe(['data', 'links', 'meta']);
});

it('wraps a plain DataCollection at the root under the global key, but leaves it a bare array nested', function (): void {
    $wrapped = convertWithWrap(new ClassT(DataClassReflector::DATA_COLLECTION, [ScalarT::int(), new ClassT(AuthorData::class)]), new WrapResolver('data'));

    expect($wrapped['root'])->toBe([
        'type' => 'object',
        'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/AuthorData']]],
        'required' => ['data'],
    ]);

    // With no wrap configured the same collection is a bare array (no envelope).
    $bare = convertWithWrap(new ClassT(DataClassReflector::DATA_COLLECTION, [ScalarT::int(), new ClassT(AuthorData::class)]), new WrapResolver);
    expect($bare['root']['type'])->toBe('array');
});

it('reads a literal defaultWrap() override off the class, and null for a class without one', function (): void {
    expect((new WrapResolver)->key(WrappedData::class))->toBe('record')
        ->and((new WrapResolver('data'))->key(AuthorData::class))->toBe('data')
        ->and((new WrapResolver)->key(AuthorData::class))->toBeNull()
        ->and((new WrapResolver)->key(null))->toBeNull();
});

// include / exclude / only / except request partials.

it('detects only the overridden allowedRequest*() partials on a Data class', function (): void {
    // WrappedData overrides allowedRequestIncludes() + allowedRequestOnly(); exclude/except are the inert
    // base methods, so they aren't documented.
    expect((new DataClassReflector)->requestPartials(WrappedData::class))->toBe(['include', 'only'])
        ->and((new DataClassReflector)->requestPartials(AuthorData::class))->toBe([]);
});

it('adds the overridden partials as query params on an action returning the Data class', function (): void {
    /** @var Router $router */
    $router = app('router');
    $router->get('api/wrapped', [FormController::class, 'index']);

    app()->instance(TypeEngine::class, new StubTypeEngine(analyses: [
        'Workbench\\App\\Http\\Controllers\\FormController::index' => new ActionAnalysis(
            returns: [new ReturnSite(new ClassT(WrappedData::class), new SourceLocation(''))],
        ),
    ]));

    $operation = generateDocument()->document->toArray()['paths']['/api/wrapped']['get'];
    $byName = paramsByName($operation);

    // include + only are documented as optional comma-list string query params; exclude/except are not.
    expect(array_keys($byName))->toContain('include', 'only')
        ->and($byName)->not->toHaveKeys(['exclude', 'except'])
        ->and($byName['include']['in'])->toBe('query')
        ->and($byName['include']['required'] ?? false)->toBeFalse()
        ->and($byName['include']['schema']['type'])->toBe('string')
        ->and($byName['only']['x-docuccino']['provenance'][0]['producer'])->toBe('integration:spatie-data');
});

// Global name-mapping strategy threaded into input + output keys.

it('applies the global name-mapping strategy to every unmapped key (input + output)', function (?string $mapper, string $expected): void {
    $reflector = new DataClassReflector(globalInputMapper: $mapper, globalOutputMapper: $mapper);

    // displayName has no map attribute, so the global strategy governs it in both directions.
    expect($reflector->inputName(PlainCasedData::class, 'displayName'))->toBe($expected)
        ->and($reflector->outputName(PlainCasedData::class, 'displayName'))->toBe($expected);
})->with([
    'snake' => ['Spatie\\LaravelData\\Mappers\\SnakeCaseMapper', 'display_name'],
    'camel' => ['Spatie\\LaravelData\\Mappers\\CamelCaseMapper', 'displayName'],
    'studly' => ['Spatie\\LaravelData\\Mappers\\StudlyCaseMapper', 'DisplayName'],
    'lower' => ['Spatie\\LaravelData\\Mappers\\LowerCaseMapper', 'displayname'],
    'upper' => ['Spatie\\LaravelData\\Mappers\\UpperCaseMapper', 'DISPLAYNAME'],
]);

it('lets an explicit #[MapName] win over the global strategy, and degrades an unknown global mapper', function (): void {
    $snake = new DataClassReflector(globalInputMapper: 'Spatie\\LaravelData\\Mappers\\SnakeCaseMapper', globalOutputMapper: 'Spatie\\LaravelData\\Mappers\\SnakeCaseMapper');

    // userName carries #[MapName('handle')], so the attribute wins and the global default is ignored.
    expect($snake->inputName(PlainCasedData::class, 'userName'))->toBe('handle')
        ->and($snake->outputName(PlainCasedData::class, 'userName'))->toBe('handle');

    // An unrecognised global mapper class degrades to the property name (never leaks the FQCN).
    $unknown = new DataClassReflector(globalInputMapper: 'App\\Mappers\\Custom', globalOutputMapper: 'App\\Mappers\\Custom');
    expect($unknown->inputName(PlainCasedData::class, 'displayName'))->toBe('displayName');

    // With no global strategy the property name is used verbatim.
    expect((new DataClassReflector)->outputName(PlainCasedData::class, 'displayName'))->toBe('displayName');
});

it('applies distinct input and output global strategies independently', function (): void {
    $reflector = new DataClassReflector(globalInputMapper: 'Spatie\\LaravelData\\Mappers\\SnakeCaseMapper', globalOutputMapper: 'Spatie\\LaravelData\\Mappers\\StudlyCaseMapper');

    expect($reflector->inputName(PlainCasedData::class, 'displayName'))->toBe('display_name')
        ->and($reflector->outputName(PlainCasedData::class, 'displayName'))->toBe('DisplayName');
});

/*
 * The names laravel-data gives, per property and global strategy: a property's own map, then its class's,
 * then the application's strategy. Where a release before 4.24 differs, its names follow: it put the
 * strategy before the class and ignored a literal there.
 */
dataset('names laravel-data gives', [
    'the class alone' => [CamelCasedData::class, 'fleet_number', null, null, ['fleetNumber', 'fleetNumber']],
    'the class and a global strategy' => [CamelCasedData::class, 'fleet_number', SnakeCaseMapper::class, StudlyCaseMapper::class, ['fleetNumber', 'fleetNumber'], ['fleet_number', 'FleetNumber']],
    'a global strategy on the way out only' => [CamelCasedData::class, 'fleet_number', null, SnakeCaseMapper::class, ['fleetNumber', 'fleetNumber'], ['fleetNumber', 'fleet_number']],
    'a global strategy on the way in only' => [CamelCasedData::class, 'fleet_number', SnakeCaseMapper::class, null, ['fleetNumber', 'fleetNumber'], ['fleet_number', 'fleetNumber']],
    'a global strategy alone' => [PlainCasedData::class, 'displayName', SnakeCaseMapper::class, StudlyCaseMapper::class, ['display_name', 'DisplayName']],
    'a property map over both' => [CamelCasedData::class, 'own_ref', StudlyCaseMapper::class, StudlyCaseMapper::class, ['ref', 'ref']],
    'a property map one way, the class the other' => [CamelCasedData::class, 'display_name', null, null, ['displayName', 'label']],
    'a property map one way, the class and a global strategy the other' => [CamelCasedData::class, 'display_name', StudlyCaseMapper::class, StudlyCaseMapper::class, ['displayName', 'label'], ['DisplayName', 'label']],
    // A map for one direction beats a map for both, whichever is written first, on a property as on a class.
    'a property map for both ways and one for each' => [DirectionallyMappedData::class, 'fleet_number', null, null, ['in', 'out']],
    'a class map for both ways and one for each' => [DirectionallyMappedData::class, 'display_name', null, null, ['displayName', 'DisplayName']],
    'laravel-data\'s mapper written as an object' => [DirectionallyMappedData::class, 'ownRef', null, null, ['own_ref', 'own_ref']],
    'a literal on the class' => [LiteralNamedData::class, 'fleet_number', null, null, ['everything', 'everything'], ['fleet_number', 'fleet_number']],
    'a literal on the class and a global strategy' => [LiteralNamedData::class, 'fleet_number', StudlyCaseMapper::class, null, ['everything', 'everything'], ['FleetNumber', 'fleet_number']],
]);

it('names a property as the installed laravel-data does', function (string $fqcn, string $property, ?string $globalInput, ?string $globalOutput, array $names, ?array $before424 = null): void {
    bootLaravelData(null);
    config()->set('data.name_mapping_strategy', ['input' => $globalInput, 'output' => $globalOutput]);
    app()->forgetInstance(DataConfig::class);
    $expected = version_compare((string) InstalledVersions::getVersion('spatie/laravel-data'), '4.24', '>=') ? $names : $before424 ?? $names;

    $theirs = app(DataConfig::class)->getDataClass($fqcn)->properties[$property];
    expect([$theirs->inputMappedName ?? $property, $theirs->outputMappedName ?? $property])->toBe($expected);

    $reflector = app(DataClassReflector::class);
    expect([$reflector->inputName($fqcn, $property), $reflector->outputName($fqcn, $property)])->toBe($expected);
})->with('names laravel-data gives');

it('names a property in the order of either release, whichever is installed', function (string $fqcn, string $property, ?string $globalInput, ?string $globalOutput, array $names, ?array $before424 = null): void {
    foreach ([[true, $names], [false, $before424 ?? $names]] as [$classMapFirst, $expected]) {
        $reflector = new DataClassReflector($globalInput, $globalOutput, $classMapFirst);
        expect([$reflector->inputName($fqcn, $property), $reflector->outputName($fqcn, $property)])->toBe($expected);
    }
})->with('names laravel-data gives');

/*
 * The diagnostic is owed exactly where the published name is not the one laravel-data uses, so each row is
 * asked of laravel-data as well.
 */
it('reports a mapper exactly where the name it gives is not the one published', function (string $fqcn, string $property, ?string $global, bool $input, ?string $reported, ?string $before424 = null): void {
    bootLaravelData(null);
    config()->set('data.name_mapping_strategy', ['input' => $global, 'output' => $global]);
    app()->forgetInstance(DataConfig::class);

    $theirs = app(DataConfig::class)->getDataClass($fqcn)->properties[$property];
    $reported = version_compare((string) InstalledVersions::getVersion('spatie/laravel-data'), '4.24', '>=') ? $reported : $before424 ?? $reported;
    $sent = ($input ? $theirs->inputMappedName : $theirs->outputMappedName) ?? $property;
    $reflector = app(DataClassReflector::class);
    $published = $input ? $reflector->inputName($fqcn, $property) : $reflector->outputName($fqcn, $property);

    expect($reflector->unreadMapper($fqcn, $property, $input))->toBe($reported)
        ->and($published === (string) $sent)->toBe($reported === null);
})->with([
    'a literal that is also a class name' => [DirectionallyMappedData::class, 'opened_at', null, true, null],
    'a literal on the class' => [LiteralNamedData::class, 'fleet_number', null, true, null],
    'the application\'s mapper on the class' => [CustomMappedData::class, 'displayName', null, true, ReversedNameMapper::class],
    'the application\'s mapper as the global strategy' => [PlainCasedData::class, 'displayName', ReversedNameMapper::class, false, ReversedNameMapper::class],
    // Which of the two names it depends on the release.
    'the application\'s mapper as the global strategy, and laravel-data\'s on the class' => [CamelCasedData::class, 'fleet_number', ReversedNameMapper::class, true, null, ReversedNameMapper::class],
    'the application\'s mapper as an object, on the way in' => [DirectionallyMappedData::class, 'closed_at', null, true, ReversedNameMapper::class],
    'and on the way out, where another map names it' => [DirectionallyMappedData::class, 'closed_at', null, false, null],
]);

it('reports an unread mapper once, on the side of the API that uses it', function (): void {
    $metadata = [
        CustomMappedData::class => new ClassMetadata(CustomMappedData::class, [new PropertyMetadata('displayName', ScalarT::string())]),
        DirectionallyMappedData::class => new ClassMetadata(DirectionallyMappedData::class, [new PropertyMetadata('closed_at', ScalarT::string())]),
    ];
    $responses = static function (string $fqcn) use ($metadata): array {
        $components = new ComponentRegistry;
        (new SchemaConverter([new DataSchema, ...DefaultTypeMappers::all()], new StubTypeEngine(classes: $metadata), $components))->toSchema(new ClassT($fqcn));

        return array_column(diagnosticsCoded($components->diagnostics(), 'spatie-data.unknown-mapper'), 'message');
    };

    expect($responses(CustomMappedData::class))->toHaveCount(1)
        ->and($responses(CustomMappedData::class)[0])->toContain(ReversedNameMapper::class)->toContain('responses')
        // Its mapper is for requests alone.
        ->and($responses(DirectionallyMappedData::class))->toBe([]);
});
