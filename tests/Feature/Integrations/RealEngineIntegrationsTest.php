<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Extensions\Validation\RuleSet;
use Docuccino\Core\Extensions\Validation\ValidationRule;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\CallableRef;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\NullTypeEngine;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Inference\PhpStan\Extensions\ConditionalAttributeReturnTypeExtension;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;
use Docuccino\Laravel\Integrations\ApiResources\JsonResourceSchema;
use Docuccino\Laravel\Integrations\ApiResources\WrappedResource;
use Docuccino\Laravel\Integrations\FormRequest\ShapeToRuleSet;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateConfig;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateFacts;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateParameters;
use Docuccino\Laravel\Integrations\SpatieData\DataValidationRules;
use Docuccino\Laravel\Integrations\TimacdonaldJsonApi\TimacdonaldJsonApiResourceSchema;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\DigestCollection as DigestFixtureCollection;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\DigestResource as DigestFixtureResource;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\GazetteCollection as GazetteFixtureCollection;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\GazetteResource as GazetteFixtureResource;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\ListedCollection as ListedFixtureCollection;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\MultiShapeResource;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\PartlyDynamicMetaResource;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\ReleaseResource as EnvelopedFixtureResource;
use Docuccino\Laravel\Tests\Fixtures\TimacdonaldJsonApi\TimacdonaldArticleResource;
use Illuminate\Http\Resources\ConditionallyLoadsAttributes;
use Illuminate\Http\Resources\Json\JsonResource;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * Real-engine (out-of-process) coverage for the inference-dependent half of the integrations: the
 * type recovery they lean on, exercised by the actual PHPStan/Larastan engine rather than the
 * deterministic stub. The in-process unit tests drive the mappers; these prove the other half.
 */
beforeEach(function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
});

it('recovers a constant status from a Data calculateResponseStatus() override', function (): void {
    // Return-type inference over the override yields a literal int — the recovery half
    // DataResponseStatus reads to re-home a 201 response.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Data/CreatedThingData.php',
        'App\\Data\\CreatedThingData',
        'calculateResponseStatus',
    ));

    $type = $analysis->returns[0]->type ?? null;
    expect($type)->toBeInstanceOf(LiteralT::class)
        ->and($type->value)->toBe(201);
})->group('fixture');

it('narrows a route-name conditional status override to the status each route takes', function (): void {
    // The whole fold on the real engine: PHPStan folds the override's return type to `200|201` and the
    // trace reads the ternary off the AST, so the create route publishes 201 and every other route
    // publishes 200 — where before, all of them published both and a GET carried a 201 the server can
    // never send. Three spellings in one invocation, because a PHPStan container costs more to boot than
    // the analyses behind it.
    $result = FixtureRunner::dataResponseStatuses(
        'app/Data/ConditionalThingData.php',
        'App\\Data\\ConditionalThingData',
        'App\\Data\\GuardedThingData',
        'App\\Data\\FlaggedThingData',
    );

    $ternary = $result['statuses']['App\\Data\\ConditionalThingData'];
    expect($ternary['things.store'])->toBe([201])
        ->and($ternary['things.publish'])->toBe([200])
        ->and($ternary['things.show'])->toBe([200])
        // Route::named() answers false before it looks at a pattern when the route has no name.
        ->and($ternary['unnamed'])->toBe([200])
        // A narrowed status is not a degradation, so nothing is reported.
        ->and($result['diagnostics']['App\\Data\\ConditionalThingData'])->toBe([]);

    // No dependency-file row here: on the real engine the analysis AND the trace each report the override's
    // own file, so removing either recording leaves such an assertion green and it can only fail if both
    // go. Where the trace is the ONLY source — the stub row in DataRouteConditionalStatusTest, whose
    // scripted analysis carries no files at all — it fails as soon as the trace stops recording.
})->group('fixture');

it('keeps the whole union for a route decision written with two returns', function (): void {
    // The count the narrowing gates on is the count the ANALYSER's walk hands over, not the one a plain
    // parse would — so both shapes that carry a second `return` are measured against the real Tracer.
    // A guard clause is the same decision spelled the other way and is deliberately outside the boundary;
    // an unreachable branch above the ternary is the case where PHPStan could have handed the fold one
    // return where the source has two, which would narrow a body it must not. It hands over both, and
    // its return-type fold keeps the unreachable arm too, so the two halves agree and nothing narrows.
    $result = FixtureRunner::dataResponseStatuses(
        'app/Data/ConditionalThingData.php',
        'App\\Data\\GuardedThingData',
        'App\\Data\\FlaggedThingData',
    );

    foreach (['things.store', 'things.publish', 'things.show', 'unnamed'] as $route) {
        expect($result['statuses']['App\\Data\\GuardedThingData'][$route])->toBe([200, 201])
            ->and($result['statuses']['App\\Data\\FlaggedThingData'][$route])->toBe([200, 201, 202]);
    }

    // Publishing the union is the honest answer here, not a degradation, so neither reports anything.
    expect($result['diagnostics']['App\\Data\\GuardedThingData'])->toBe([])
        ->and($result['diagnostics']['App\\Data\\FlaggedThingData'])->toBe([]);
})->group('fixture');

it('recovers an API resource toArray shape as a constant array shape', function (): void {
    // UserResource::toArray (@mixin User) → array{id, name, email, role, badge}; the last two are
    // conditional fields.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Resources/UserResource.php',
        'App\\Http\\Resources\\UserResource',
        'toArray',
    ));

    $type = $analysis->returns[0]->type ?? null;
    expect($type)->toBeInstanceOf(ArrayShapeT::class);

    $keys = array_map(static fn ($field): string => (string) $field->key, $type->fields);
    expect($keys)->toBe(['id', 'name', 'email', 'role', 'badge']);
})->group('fixture');

it('types API resource conditional fields as T|MissingValue', function (): void {
    // The framework declares `when(...)`/`whenLoaded(...)` as `MissingValue|mixed`, which PHPStan
    // collapses to `mixed` — the field would come out required with a permissive `{}`. The engine
    // types them as the value they give beside `MissingValue`, so it recovers both the value type and the
    // MissingValue marker that ToArrayObject strips to make the field optional.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Resources/UserResource.php',
        'App\\Http\\Resources\\UserResource',
        'toArray',
    ));

    $byKey = [];
    foreach (($analysis->returns[0]->type->fields ?? []) as $field) {
        $byKey[(string) $field->key] = $field->type;
    }

    $missing = 'Illuminate\\Http\\Resources\\MissingValue';
    $hasMissing = static fn (DType $t): bool => $t instanceof UnionT
        && array_filter($t->members, static fn (DType $m): bool => $m instanceof ClassT && $m->fqcn === $missing) !== [];
    $literalValue = static fn (DType $t): array => array_values(array_map(
        static fn (LiteralT $l) => $l->value,
        array_filter(($t instanceof UnionT ? $t->members : [$t]), static fn (DType $m): bool => $m instanceof LiteralT),
    ));

    // `role` (value form) and `badge` (whenLoaded closure form) both carry the marker (→ optional)
    // plus the concrete recovered value type.
    expect($hasMissing($byKey['role']))->toBeTrue()
        ->and($literalValue($byKey['role']))->toBe(['member'])
        ->and($hasMissing($byKey['badge']))->toBeTrue()
        ->and($literalValue($byKey['badge']))->toBe(['gold']);
})->group('fixture');

it('publishes what every conditional helper of a resource sends, and requires only what is always sent', function (): void {
    $object = conditionalResource('ManifestResource');

    // A helper with no default leaves its key out, a resource around one with it: `MissingValue` is dropped by
    // ConditionallyLoadsAttributes::removeMissingValues(). A default is always sent, and so is null, which is
    // what a resource built around null is sent as.
    expect($object['required'])->toBe(['id', 'depot_or_none', 'depot_read', 'depot_label', 'parcels_or_zero', 'full_or', 'nested', 'always', 'shared'])
        // One list of keys beside the resource's own, so a helper nobody asserts below cannot go unseen.
        ->and($object['properties'])->toHaveCount(35)
        // A relation to any model says it is one, and of none which members it has.
        ->and($object['properties']['loaded_any'])->toBe(['type' => ['object', 'null']]);

    $nullable = array_keys(array_filter($object['properties'], static fn (array $schema): bool => in_array('null', (array) ($schema['type'] ?? []), true)
        || in_array(['type' => 'null'], $schema['anyOf'] ?? [], true)));
    // Null where the depot a manifest has may be none, or where the attribute itself is null.
    expect($nullable)->toBe(['depot', 'depot_made', 'depot_or_none', 'depot_read', 'loaded', 'loaded_any', 'depot_name', 'depot_label', 'empty_note', 'appended']);

    $types = array_map(static fn (array $schema): mixed => $schema['type'] ?? null, $object['properties']);
    expect(array_intersect_key($types, array_flip(['depots', 'parcel_weight', 'parcels_count', 'parcels_text', 'parcels_or_zero', 'heavy', 'has_parcels', 'code', 'code_upper', 'note', 'noted'])))
        ->toBe([
            'depots' => 'array',
            'parcel_weight' => 'integer',
            'parcels_count' => 'integer',
            'parcels_text' => 'string',
            'parcels_or_zero' => 'integer',
            'heavy' => 'integer',
            'has_parcels' => 'boolean',
            'code' => 'string',
            'code_upper' => 'string',
            'note' => 'string',
            'noted' => 'string',
        ])
        // A sum is whatever the database gives, and a request's input anything: left out or not, not typed.
        ->and($object['properties']['grams'])->toBe([])
        ->and($object['properties']['unread'])->toBe([])
        // Laravel filters a nested array the same way, and one left with no keys is sent as `[]`.
        ->and($object['properties']['nested']['anyOf'][0]['properties'])->toHaveKey('depot')
        ->and($object['properties']['nested']['anyOf'][0])->not->toHaveKey('required')
        ->and($object['properties']['nested']['anyOf'][1])->toBe(['type' => 'array', 'maxItems' => 0]);
})->group('fixture');

it('publishes the same of a helper called on the parent, handed any callable, or written anew', function (): void {
    $object = conditionalResource('SealedManifestResource');
    $types = array_map(static fn (array $schema): mixed => $schema['type'] ?? null, $object['properties']);

    // Its own whenLoaded() says nothing of what it gives, and hands on the framework's: the key may be gone.
    // The one it declares as a boolean is always sent.
    expect($object['required'])->toBe(['id', 'exists', 'called_default', 'named'])
        ->and($object['properties']['raw'])->toBe([])
        ->and([$object['properties']['depot'], $object['properties']['plain']])->toBe([['type' => ['object', 'null']], ['type' => ['object', 'null']]])
        // Laravel sends "AB" and 2, not the name of the function nor the method's own parts.
        ->and(array_diff_key($types, array_flip(['id', 'raw', 'depot', 'plain'])))->toBe([
            'exists' => 'boolean',
            'counted' => 'integer',
            'chosen' => 'string',
            'upper' => 'string',
            'formatted' => 'integer',
            'called_default' => 'integer',
            // Every other helper calls closures only, so here the name is what is sent.
            'named' => null, // either of two names
            'never' => 'string',
        ])
        ->and($object['properties']['upper'])->not->toHaveKey('const')
        ->and(json_encode($object['properties']['named']))->toContain('strtoupper');
})->group('fixture');

it('sends null for a relation only where it can be null', function (): void {
    $properties = conditionalResource('UntypedManifestResource')['properties'];

    // A callback that takes a collection is given one: a relation that lists is never null.
    expect($properties['stops']['type'])->toBe(['array', 'object'])
        // Nothing says whether this one lists.
        ->and(json_encode($properties['depot']))->toContain('null')
        ->and(json_encode($properties['depot_resource']))->toContain('null')
        ->and(json_encode($properties['exists']))->toContain('null')
        ->and(json_encode($properties['exists']))->toContain('false')->not->toContain('true');
})->group('fixture');

it('rebuilds a resource when the model it is written around changes', function (string $resource, string $model): void {
    ensureFixtureAvailable(FixtureRunner::available());

    // Whether the depot of a manifest may be none is written in the model, what its name is in the depot, and
    // neither in a file the resource runs.
    $dependencies = ActionAnalysis::fromArray(FixtureRunner::analyze("app/Http/Resources/{$resource}.php", 'App\\Http\\Resources\\'.$resource, 'toArray'))->dependencyFiles;

    expect(fragmentAcrossDependencyEdit($dependencies, 'app/Models/'.$model.'.php'))->toBe(['warm' => true, 'staleAfterEdit' => true]);
})->with(['named by @mixin' => 'ManifestResource', 'named by @property' => 'SealedManifestResource'])->with(['Manifest', 'Depot'])->group('fixture');

it('knows every conditional helper the installed framework gives a resource', function (): void {
    $helpers = array_values(array_filter(array_map(
        static fn (ReflectionMethod $method): string => $method->getName(),
        (new ReflectionClass(ConditionallyLoadsAttributes::class))->getMethods(),
    ), static fn (string $name): bool => ! in_array($name, ['filter', 'mergeData', 'removeMissingValues', 'hasPivotLoaded', 'hasPivotLoadedAs'], true)));
    $known = (new ReflectionClassConstant(ConditionalAttributeReturnTypeExtension::class, 'PARAMETERS'))->getValue();

    expect(count($helpers))->toBeGreaterThan(14);

    foreach ($helpers as $name) {
        $parameters = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), (new ReflectionMethod(JsonResource::class, $name))->getParameters());

        expect($known[$name] ?? null)->toBe($parameters, $name);
    }
});

it('recovers a magic-attribute Eloquent model column universe from @property docblocks via classMetadata', function (): void {
    // App\Models\Product declares no public column properties — its attributes are magic, documented
    // with class-level @property/@property-read tags (the ide-helper convention). The engine recovers
    // those tags as the model's typed column universe, through the same classMetadata path
    // ModelSchema consumes.
    $metadata = ClassMetadata::fromArray(FixtureRunner::classMetadata('App\\Models\\Product'));

    $byName = [];
    foreach ($metadata->properties as $property) {
        $byName[$property->name] = $property->type;
    }

    // Every documented column recovers, including the @property-read one (`name`) — no public
    // property and no cast, so the docblock is its only possible source. Framework bookkeeping props
    // may also be present.
    expect($byName)->toHaveKeys(['id', 'sku', 'description', 'name']);

    // Precise types from the docblock grammar: id is an int, the ?string column is a string|null
    // union, and a @property-read column is a plain string.
    expect($byName['id']->canonicalKey())->toBe(ScalarT::int()->canonicalKey())
        ->and($byName['name']->canonicalKey())->toBe(ScalarT::string()->canonicalKey())
        ->and($byName['description'])->toBeInstanceOf(UnionT::class)
        ->and(array_filter($byName['description']->members, static fn ($m): bool => $m instanceof NullT))->not->toBeEmpty();
})->group('fixture');

it('recovers a real Data class shape via classMetadata (property types, not a stub)', function (): void {
    // The real engine reflects App\Data\ArticleData's typed public properties.
    $metadata = ClassMetadata::fromArray(FixtureRunner::classMetadata('App\\Data\\ArticleData'));

    $byName = [];
    foreach ($metadata->properties as $property) {
        $byName[$property->name] = $property->type;
    }

    expect(array_keys($byName))->toBe(['id', 'title', 'subtitle', 'summary']);

    // Precise types recovered by reflection: id is an integer, subtitle is nullable.
    expect($byName['id']->canonicalKey())->toBe(ScalarT::int()->canonicalKey());

    $subtitle = $byName['subtitle'];
    expect($subtitle)->toBeInstanceOf(UnionT::class)
        ->and(array_filter($subtitle->members, static fn ($m): bool => $m instanceof NullT))->not->toBeEmpty();

    // `string|Optional` keeps spatie's Optional marker in the union — Optional-union properties
    // survive reflection.
    $summary = $byName['summary'];
    expect($summary)->toBeInstanceOf(UnionT::class)
        ->and(array_filter(
            $summary->members,
            static fn ($m): bool => $m instanceof ClassT && str_contains($m->fqcn, 'Optional'),
        ))->not->toBeEmpty();
})->group('fixture');

it('threads the item resource type through Resource::collection() via the collection stub', function (): void {
    // The framework docblocks `collection()` as a bare AnonymousResourceCollection (no generic), so
    // the item type is lost and the mapper emits `items: []`. The JsonResourceCollection stub makes
    // it generic and returns `AnonymousResourceCollection<static>`, so the concrete item resource
    // lands in typeArgs — what JsonResourceSchema reads to type the array items.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Controllers/SpikeController.php',
        'App\\Http\\Controllers\\SpikeController',
        'resourceCollection',
    ));

    $type = $analysis->returns[0]->type ?? null;
    expect($type)->toBeInstanceOf(ClassT::class)
        ->and($type->fqcn)->toBe('Illuminate\\Http\\Resources\\Json\\AnonymousResourceCollection')
        ->and($type->typeArgs[0] ?? null)->toBeInstanceOf(ClassT::class)
        ->and($type->typeArgs[0]->fqcn)->toBe('App\\Http\\Resources\\UserResource');
})->group('fixture');

it('types $model->toResource(Class) and $collection->toResourceCollection(Class) via the stubs', function (): void {
    // toResource(UserResource::class) recovers the named resource (not a bare JsonResource).
    $resource = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Controllers/SpikeController.php',
        'App\\Http\\Controllers\\SpikeController',
        'modelToResource',
    ));
    $resourceType = $resource->returns[0]->type ?? null;
    expect($resourceType)->toBeInstanceOf(ClassT::class)
        ->and($resourceType->fqcn)->toBe('App\\Http\\Resources\\UserResource');

    // toResourceCollection(UserResource::class) recovers AnonymousResourceCollection<UserResource>.
    $collection = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Controllers/SpikeController.php',
        'App\\Http\\Controllers\\SpikeController',
        'collectionToResourceCollection',
    ));
    $collectionType = $collection->returns[0]->type ?? null;
    expect($collectionType)->toBeInstanceOf(ClassT::class)
        ->and($collectionType->fqcn)->toBe('Illuminate\\Http\\Resources\\Json\\AnonymousResourceCollection')
        ->and($collectionType->typeArgs[0] ?? null)->toBeInstanceOf(ClassT::class)
        ->and($collectionType->typeArgs[0]->fqcn)->toBe('App\\Http\\Resources\\UserResource');
})->group('fixture');

it('merges multiple toArray return sites and recurses nested conditionals through the real engine', function (): void {
    // The engine pairs each `return` with a ReturnSite: ProfileResource has two (minimal and full),
    // and the full branch's nested `meta` carries a `when(...)` field typed `string|MissingValue`.
    // This is the recovery half of multi-site + nested-conditional merging, not the mapper mechanics.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Resources/ProfileResource.php',
        'App\\Http\\Resources\\ProfileResource',
        'toArray',
    ));

    $shapes = array_values(array_filter(
        array_map(static fn ($return): DType => $return->type, $analysis->returns),
        static fn (DType $t): bool => $t instanceof ArrayShapeT && ! $t->isList,
    ));
    expect($shapes)->toHaveCount(2);

    $keySets = array_map(
        static fn (ArrayShapeT $s): array => array_map(static fn ($f): string => (string) $f->key, $s->fields),
        $shapes,
    );
    expect($keySets)->toContain(['id', 'name'])
        ->and($keySets)->toContain(['id', 'email', 'meta']);

    // Drive the real-recovered multi-site analysis through the mapper (keyed onto a loadable fixture,
    // since the mapper's guard reflects the class) and assert the merged contract.
    $engine = new StubTypeEngine(analyses: [MultiShapeResource::class.'::toArray' => $analysis]);
    $components = new ComponentRegistry;
    $converter = new SchemaConverter([new JsonResourceSchema, ...DefaultTypeMappers::all()], $engine, $components);
    $converter->toSchema(new ClassT(MultiShapeResource::class));

    $object = $components->schemas()['MultiShapeResource'];
    // Union of keys; only `id` (in both sites, non-optional) is required.
    expect(array_keys($object['properties']))->toBe(['id', 'name', 'email', 'meta'])
        ->and($object['required'])->toBe(['id']);
    // The nested conditional recurses: meta.role is optional, meta.name required.
    expect($object['properties']['meta']['type'])->toBe('object')
        ->and($object['properties']['meta']['required'])->toBe(['name'])
        ->and($object['properties']['meta']['properties'])->toHaveKey('role');
})->group('fixture');

it('recovers merge()/mergeWhen() as MergeValue<array{…}> and splices the keys through the real engine', function (): void {
    // With the merge stub the engine types `merge([...])` as MergeValue<array{name,email}> and
    // `mergeWhen($c, [...])` as MergeValue<array{role}>|MissingValue — the recovery half of the
    // key splice, not the splice mechanics.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Resources/DashboardResource.php',
        'App\\Http\\Resources\\DashboardResource',
        'toArray',
    ));

    $shape = $analysis->returns[0]->type ?? null;
    expect($shape)->toBeInstanceOf(ArrayShapeT::class);

    // At least one field is a MergeValue (the int-keyed merge entries) — the stub threaded the
    // generic through rather than collapsing to mixed.
    $mergeValue = 'Illuminate\\Http\\Resources\\MergeValue';
    $carriesMerge = static function (DType $t) use ($mergeValue): bool {
        $members = $t instanceof UnionT ? $t->members : [$t];

        return array_filter($members, static fn (DType $m): bool => $m instanceof ClassT && is_a($m->fqcn, $mergeValue, true)) !== [];
    };
    expect(array_filter($shape->fields, static fn ($f): bool => $carriesMerge($f->type)))->not->toBeEmpty();

    // Then the splice: merged keys sit beside id, unconditional merge keys required, mergeWhen key
    // optional, and no leftover int key.
    $engine = new StubTypeEngine(analyses: [MultiShapeResource::class.'::toArray' => $analysis]);
    $components = new ComponentRegistry;
    $converter = new SchemaConverter([new JsonResourceSchema, ...DefaultTypeMappers::all()], $engine, $components);
    $converter->toSchema(new ClassT(MultiShapeResource::class));

    $object = $components->schemas()['MultiShapeResource'];
    expect(array_keys($object['properties']))->toBe(['id', 'name', 'email', 'role'])
        ->and($object['properties'])->not->toHaveKey('0')
        ->and($object['required'])->toBe(['id', 'name', 'email']);
})->group('fixture');

it('recovers the resource-collection paginating terminal + kind through the real engine', function (string $method, string $kind, string $terminal): void {
    // The static return type is AnonymousResourceCollection<UserResource> for every mode; only the
    // call-graph terminal distinguishes them, so the real PaginationTerminalVisitor has to find the
    // paginate/simplePaginate/cursorPaginate call on the Eloquent builder receiver.
    $trace = FixtureRunner::tracePaginationTerminal(
        'app/Http/Controllers/UserPageController.php',
        'App\\Http\\Controllers\\UserPageController',
        $method,
    );

    expect($trace['paginates'])->toBeTrue()
        ->and($trace['kind'])->toBe($kind)
        ->and($trace['terminal'])->toBe($terminal)
        // Nothing renamed the key, so the framework default stands.
        ->and($trace['pageName'])->toBeNull();
})->with([
    'paginate → length' => ['lengthAware', 'length', 'paginate'],
    'simplePaginate → simple' => ['simple', 'simple', 'simplePaginate'],
    'cursorPaginate → cursor' => ['cursor', 'cursor', 'cursorPaginate'],
])->group('fixture');

it('recovers a resource collection page-size key from the request through the real engine', function (): void {
    // No Query Builder in this call graph at all: the SHARED terminal detector has to follow
    // `paginate($perPage)`'s argument back through the local variable and into `ListPageSize::clamp()`,
    // so a resource collection and a QB chain of the same shape name the same key.
    $trace = FixtureRunner::tracePaginationTerminal(
        'app/Http/Controllers/RequestPagedCollectionController.php',
        'App\\Http\\Controllers\\RequestPagedCollectionController',
        'index',
    );

    expect($trace['paginates'])->toBeTrue()
        ->and($trace['terminal'])->toBe('paginate')
        ->and($trace['pageSizeKey'])->toBe('per_page')
        ->and($trace['pageSizeDefault'])->toBeNull();
})->group('fixture');

it('claims no page-size key for a terminal whose size is a call-site literal, on the real engine', function (string $method): void {
    // The negative path on the shared detector: `paginate(15)` reads nothing off the request.
    $trace = FixtureRunner::tracePaginationTerminal(
        'app/Http/Controllers/UserPageController.php',
        'App\\Http\\Controllers\\UserPageController',
        $method,
    );

    expect($trace['paginates'])->toBeTrue()
        ->and($trace['pageSizeKey'])->toBeNull();
})->with(['lengthAware', 'simple', 'cursor'])->group('fixture');

it('recovers a page key the call site renamed through the real engine', function (): void {
    // `paginate(15, ['*'], 'p')` — the fold has to reach the third argument past a `['*']` columns
    // array, or the document names a key this endpoint does not read.
    $trace = FixtureRunner::tracePaginationTerminal(
        'app/Http/Controllers/UserPageController.php',
        'App\\Http\\Controllers\\UserPageController',
        'renamedKey',
    );

    expect($trace['kind'])->toBe('length')
        ->and($trace['pageName'])->toBe('p');
})->group('fixture');

it('documents the status Laravel gives a resource, by whether its model was just stored', function (string $method, array $statuses, string $verb = 'POST'): void {
    // 201 alone where it certainly was, 200 alone where nothing stores one, both for everything between.
    expect(FixtureRunner::traceCreatedResource(
        'app/Http/Controllers/ShipmentWriteController.php',
        'App\\Http\\Controllers\\ShipmentWriteController',
        $method,
        $verb,
    )['statuses'])->toBe($statuses);
})->with([
    ['byQuery', [201]],
    ['byVariable', [201]],
    ['bySave', [201]],
    ['byAssociation', [201]],
    ['byModel', [201]],
    ['announced', [201]],
    ['shown', [200]],
    ['updated', [200]],
    ['foundByAction', [200]],
    ['closedByAction', [200]],
    ['foundOrRefused', [200]],
    ['none', [200]],
    ['byTransaction', [200, 201]],
    ['byTap', [200, 201]],
    ['byAction', [200, 201]],
    ['byHelper', [200, 201]],
    ['bySaveOrRefusal', [200, 201]],
    ['readAgain', [200, 201]],
    ['readAgainInPlace', [200, 201]],
    ['saidToBeThere', [200, 201]],
    ['storedBeside', [200, 201]],
    ['firstOrCreated', [200, 201]],
    ['upserted', [200, 201]],
    ['eitherBranch', [200, 201]],
    ['previewed', [200, 201]],
    ['previewedFirst', [200, 201]],
    ['foundOrStored', [200, 201]],
    ['foundByKeyOrStored', [200, 201]],
    ['filledIn', [200, 201]],
    ['imported', [200, 201]],
    ['reloaded', [200, 201]],
    ['responded', [200, 201]],
    ['respondedOrStored', [200, 201]],
    ['handedOver', [200, 201]],
    'a read stores nothing it cannot see' => ['imported', [200], 'GET'],
])->group('fixture');

it('keys the status on what the model, and what is not entered, declare', function (): void {
    $files = static fn (string $method): array => FixtureRunner::traceCreatedResource('app/Http/Controllers/ShipmentWriteController.php', 'App\\Http\\Controllers\\ShipmentWriteController', $method)['files'];

    // A `create()` of the model's own would no longer certainly store one.
    expect($files('byQuery'))->toContain('Shipment.php', 'ShipmentWriteController.php')
        ->and($files('imported'))->toContain('ImportsShipments.php')
        ->and($files('byHelper'))->toContain('Shipment.php')
        ->and($files('foundByAction'))->toContain('OpenShipment.php');
})->group('fixture');

it('recovers a real timacdonald JSON:API resource attributes shape and maps it to the JSON:API document', function (): void {
    // The engine reflects the timacdonald resource's toAttributes() into {title, body}.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Resources/ArticleJsonApiResource.php',
        'App\\Http\\Resources\\ArticleJsonApiResource',
        'toAttributes',
    ));

    $shape = $analysis->returns[0]->type ?? null;
    expect($shape)->toBeInstanceOf(ArrayShapeT::class)
        ->and(array_map(static fn ($field): string => (string) $field->key, $shape->fields))->toBe(['title', 'body']);

    // Real recovery → real mapper: the shape goes through the timacdonald mapper and the shared
    // JSON:API document builder. The mapper's class guard reflects the resource FQCN, so the shape is
    // seeded onto a loadable test fixture instead.
    $engine = new StubTypeEngine(analyses: [
        TimacdonaldArticleResource::class.'::toAttributes' => $analysis,
    ]);
    $components = new ComponentRegistry;
    $converter = new SchemaConverter(
        [new TimacdonaldJsonApiResourceSchema, new JsonResourceSchema, ...DefaultTypeMappers::all()],
        $engine,
        $components,
        new RepresentationPolicy,
    );
    $converter->toSchema(new ClassT(TimacdonaldArticleResource::class));

    // The hoisted component is the bare resource object; the `{data: …}` envelope is applied at the
    // response root, so a collection can reference the object directly.
    $object = $components->schemas()['TimacdonaldArticleResource'];
    expect($object['required'])->toBe(['id', 'type'])
        ->and($object['properties']['attributes']['properties'])->toHaveKeys(['title', 'body'])
        ->and($object['properties'])->not->toHaveKey('relationships');
})->group('fixture');

it('recovers spatie jsonPaginate() through the real engine and maps it to page[number]/page[size]', function (): void {
    // The shared PaginationTerminalVisitor runs in the engine subprocess: it has to spot the
    // jsonPaginate() terminal one call deep, match the where-narrowed Eloquent builder receiver, and
    // fold the two literal overrides out of the outermost call site's int args.
    $trace = FixtureRunner::traceJsonApiPaginate(
        'app/Http/Controllers/JsonApiPaginateController.php',
        'App\\Http\\Controllers\\JsonApiPaginateController',
        'index',
    );

    expect($trace['paginates'])->toBeTrue()
        ->and($trace['maxResults'])->toBe(100)
        ->and($trace['defaultSize'])->toBe(25);

    $facts = new JsonApiPaginateFacts;
    $facts->paginates = $trace['paginates'] === true;
    $facts->maxResultsOverride = is_int($trace['maxResults']) ? $trace['maxResults'] : null;
    $facts->defaultSizeOverride = is_int($trace['defaultSize']) ? $trace['defaultSize'] : null;

    $parameters = (new JsonApiPaginateParameters)->build(new JsonApiPaginateConfig, $facts, Contribution::integration('json-api-paginate'));
    $byName = [];
    foreach ($parameters as $parameter) {
        $byName[$parameter->name] = $parameter;
    }

    // Terminal + overrides become the bracketed page params, the folded literals driving the size
    // default and ceiling.
    expect(array_keys($byName))->toBe(['page[number]', 'page[size]'])
        ->and($byName['page[size]']->default)->toBe(25)
        ->and($byName['page[size]']->schemas()['']['maximum'] ?? null)->toBe(100);
})->group('fixture');

it('recovers a Validator::make() rule array inside a Queries class reached by descent from the action', function (): void {
    // The modular GET-params pattern: the action calls a Queries method that runs
    // Validator::make($input, [...]) one hop away, so the engine's bounded descent has to reach that
    // call for InlineRulesVisitor to recover the literal rule array.
    $trace = FixtureRunner::traceInlineRules(
        'app/Http/Controllers/ValidatedListController.php',
        'App\\Http\\Controllers\\ValidatedListController',
        'index',
    );

    expect(array_keys($trace['fields']))->toBe(['status', 'per_page']);

    $statusRules = array_map(static fn (array $r): string => $r['name'], $trace['fields']['status']);
    expect($statusRules)->toBe(['required', 'string']);

    $perPageRules = array_map(static fn (array $r): string => $r['name'], $trace['fields']['per_page']);
    expect($perPageRules)->toBe(['nullable', 'integer']);
})->group('fixture');

it('recovers Rule::enum(...) inside a real FormRequest rules() and diagnoses an unrecoverable field', function (): void {
    // ShapeToRuleSet alone drops Rule::enum silently — by the DType stage the descriptor is a bare
    // object. RulesMethodVisitor traces the returned array with constant folding, so the enum
    // descriptor survives with its backing values and FQCN. The closure-ruled field is recovered by
    // neither path, so it's flagged unrecoverable rather than silently dropped.
    $trace = FixtureRunner::traceRules(
        'app/Http/Requests/StoreListingRequest.php',
        'App\\Http\\Requests\\StoreListingRequest',
        'rules',
    );

    expect(array_keys($trace['fields']))->toBe(['title', 'status', 'priority'])
        ->and($trace['unrecoverable'])->toBe(['callback']);

    $titleRules = array_map(static fn (array $r): string => $r['name'], $trace['fields']['title']);
    expect($titleRules)->toBe(['required', 'string', 'max']);

    // The descriptor folds to an `enum` rule with the backing values as parameters and the enum FQCN
    // in the note — the same shape the inline path produces.
    $statusRules = [];
    foreach ($trace['fields']['status'] as $rule) {
        $statusRules[$rule['name']] = $rule;
    }
    expect(array_keys($statusRules))->toBe(['required', 'enum'])
        ->and($statusRules['enum']['parameters'])->toBe(['open', 'closed', 'draft'])
        ->and($statusRules['enum']['note'])->toBe('App\\Enums\\ListingStatus');

    // `priority` chains `->only([ListingStatus::Open, ListingStatus::Closed])` off the descriptor: the
    // engine folds each enum-case arg to its case name, narrowing the recovered case list to those
    // two backing values.
    $priorityRules = [];
    foreach ($trace['fields']['priority'] as $rule) {
        $priorityRules[$rule['name']] = $rule;
    }
    expect(array_keys($priorityRules))->toBe(['nullable', 'enum'])
        ->and($priorityRules['enum']['parameters'])->toBe(['open', 'closed'])
        ->and($priorityRules['enum']['note'])->toBe('App\\Enums\\ListingStatus');
})->group('fixture');

it('documents a real custom rule object from its #[RuleSchema] and diagnoses the unannotated sibling', function (): void {
    // `new SortCode` is invisible to the array-shape stage and PHPStan collapses it to a bare object;
    // the fold catches the `new` at the AST level, reads the class's attribute, and maps it onto the
    // rule vocabulary. The sibling rule carries no attribute, so nothing is invented.
    $trace = FixtureRunner::traceRules(
        'app/Http/Requests/StorePaymentRequest.php',
        'App\\Http\\Requests\\StorePaymentRequest',
        'rules',
    );

    expect(array_keys($trace['fields']))->toBe(['amount', 'sort_code'])
        ->and($trace['unrecoverable'])->toBe(['signature']);

    $sortCode = [];
    foreach ($trace['fields']['sort_code'] as $rule) {
        $sortCode[$rule['name']] = $rule['parameters'];
    }

    expect($sortCode)->toBe([
        'required' => [],
        'string' => [],
        'regex' => ['/[0-9]{2}-[0-9]{2}-[0-9]{2}/'],
        'min' => ['8'],
        'max' => ['8'],
        'description' => ['A UK sort code, hyphenated.'],
        'example' => ['20-15-55'],
    ]);
})->group('fixture');

it('recovers a real laravel-actions rules() array end-to-end into a RuleSet', function (): void {
    // The engine analyses the action's literal rules() array into a constant shape…
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Actions/PublishArticleAction.php',
        'App\\Actions\\PublishArticleAction',
        'rules',
    ));

    $shape = $analysis->returns[0]->type ?? null;
    expect($shape)->toBeInstanceOf(ArrayShapeT::class);

    // …which ShapeToRuleSet (the integration's recovery tail) turns into a RuleSet.
    $ruleSet = (new ShapeToRuleSet)->convert($shape);
    expect(array_keys($ruleSet->fields))->toBe(['title', 'body']);

    $ruleNames = static fn (string $field): array => array_map(
        static fn ($rule): string => $rule->name,
        $ruleSet->fields[$field],
    );
    expect($ruleNames('title'))->toBe(['required', 'string', 'max'])
        ->and($ruleNames('body'))->toBe(['required', 'string']);
})->group('fixture');

it('recovers a laravel-actions jsonResponse() envelope distinct from handle() through the real engine', function (): void {
    // The decorator returns jsonResponse($result) for JSON clients, so that method's return type is
    // the 200 wire shape: a `{data, meta}` envelope, distinct from handle()'s bare `{id}`, which
    // InferredResponsesExtension selects via responseAnalysisRef().
    $jsonResponse = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Actions/PublishArticleAction.php',
        'App\\Actions\\PublishArticleAction',
        'jsonResponse',
    ));
    $envelope = $jsonResponse->returns[0]->type ?? null;
    expect($envelope)->toBeInstanceOf(ArrayShapeT::class);
    $envelopeKeys = array_map(static fn ($field): string => (string) $field->key, $envelope->fields);
    expect($envelopeKeys)->toBe(['data', 'meta']);

    // handle()'s own shape is the bare `{id}` the decorator wrapped away — so the redirect really does
    // select a different, transformed wire shape.
    $handle = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Actions/PublishArticleAction.php',
        'App\\Actions\\PublishArticleAction',
        'handle',
    ));
    $handleShape = $handle->returns[0]->type ?? null;
    expect($handleShape)->toBeInstanceOf(ArrayShapeT::class);
    $handleKeys = array_map(static fn ($field): string => (string) $field->key, $handleShape->fields);
    expect($handleKeys)->toBe(['id'])
        ->and($envelopeKeys)->not->toBe($handleKeys);
})->group('fixture');

// Eloquent accessor / custom-cast / $with recovery.

it('recovers a classic Eloquent accessor return type through the real engine', function (): void {
    // Product::getFullLabelAttribute(): string — the accessor's own return type is what ModelSchema
    // uses to type the `full_label` append.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable(
        'app/Models/Product.php',
        'App\\Models\\Product',
        'getFullLabelAttribute',
    ));

    $type = $analysis->returns[0]->type ?? null;
    expect($type)->not->toBeNull()
        ->and($type->canonicalKey())->toBe(ScalarT::string()->canonicalKey());
})->group('fixture');

it('recovers an Attribute::make(get:) closure return type through the real engine', function (): void {
    // The `display_name` accessor returns Attribute::make(get: function (): string { … }). What
    // matters is the get closure's type, not the method's Attribute return type — so the closure is
    // located by line, the way AccessorReader locates it.
    $file = FixtureRunner::path('app/Models/Product.php');
    $line = 0;
    foreach (file($file) ?: [] as $index => $text) {
        if (str_contains($text, 'get: function')) {
            $line = $index + 1;
            break;
        }
    }
    expect($line)->toBeGreaterThan(0);

    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable(
        'app/Models/Product.php',
        '',
        '',
        $line,
    ));

    $type = $analysis->returns[0]->type ?? null;
    expect($type)->not->toBeNull()
        ->and($type->canonicalKey())->toBe(ScalarT::string()->canonicalKey());
})->group('fixture');

it('recovers a custom CastsAttributes caster get() return type through the real engine', function (): void {
    // Money::get(): float — the caster's get() return type is what ModelSchema uses to type the
    // `price` column it casts.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable(
        'app/Casts/Money.php',
        'App\\Casts\\Money',
        'get',
    ));

    $type = $analysis->returns[0]->type ?? null;
    expect($type)->not->toBeNull()
        ->and($type->canonicalKey())->toBe(ScalarT::float()->canonicalKey());
})->group('fixture');

it('recovers a spatie Data static rules() override through the real engine and merges it over inference', function (): void {
    // PublishListingData defines a static rules() (spatie's manual-rules override) mixing a pipe-string
    // rule with a Rule::enum descriptor, read through the same RulesMethodVisitor the FormRequest path
    // uses — off a static method this time.
    $trace = FixtureRunner::traceRules(
        'app/Data/PublishListingData.php',
        'App\\Data\\PublishListingData',
        'rules',
    );

    expect(array_keys($trace['fields']))->toBe(['title', 'status'])
        ->and($trace['unrecoverable'])->toBe([]);

    $titleRules = array_map(static fn (array $r): string => $r['name'], $trace['fields']['title']);
    expect($titleRules)->toBe(['required', 'string', 'max']);

    $statusByName = [];
    foreach ($trace['fields']['status'] as $rule) {
        $statusByName[$rule['name']] = $rule;
    }
    expect(array_keys($statusByName))->toBe(['required', 'enum'])
        ->and($statusByName['enum']['parameters'])->toBe(['open', 'closed', 'draft'])
        ->and($statusByName['enum']['note'])->toBe('App\\Enums\\ListingStatus');

    // Through DataValidationRules::build() the override wins per field over property-type inference
    // (both properties are plain `string`, which alone would infer `required|string`) — spatie's
    // DataValidationRulesResolver override semantics.
    $override = new RuleSet(array_map(
        static fn (array $rules): array => array_map(
            static fn (array $r): ValidationRule => new ValidationRule($r['name'], $r['parameters'], $r['note'] ?? null),
            $rules,
        ),
        $trace['fields'],
    ));

    $metadata = new ClassMetadata('App\\Data\\PublishListingData', [
        new PropertyMetadata('title', ScalarT::string()),
        new PropertyMetadata('status', ScalarT::string()),
    ]);
    $ruleSet = (new DataValidationRules)->build('App\\Data\\PublishListingData', $metadata, new NullTypeEngine, $override);

    // status now carries the override's enum descriptor (the bare `string` inference is replaced).
    expect(array_map(static fn (ValidationRule $r): string => $r->name, $ruleSet->fields['status']))->toBe(['required', 'enum'])
        ->and(array_map(static fn (ValidationRule $r): string => $r->name, $ruleSet->fields['title']))->toBe(['required', 'string', 'max']);
})->group('fixture');

it('resolves a $with relation\'s related model through the real engine', function (): void {
    // Product::seller(): BelongsTo<User, $this> — the relation return type's first type argument is the
    // related model, which ModelSchema nests under the `seller` key for a `$with` eager load.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable(
        'app/Models/Product.php',
        'App\\Models\\Product',
        'seller',
    ));

    $type = $analysis->returns[0]->type ?? null;
    expect($type)->toBeInstanceOf(ClassT::class)
        ->and(is_a($type->fqcn, 'Illuminate\\Database\\Eloquent\\Relations\\BelongsTo', true))->toBeTrue()
        ->and($type->typeArgs[0] ?? null)->toBeInstanceOf(ClassT::class)
        ->and($type->typeArgs[0]->fqcn)->toBe('App\\Models\\User');
})->group('fixture');

/**
 * The page-size key the shared detector recovers for one action of the evidence controller, on the real
 * engine: every case below differs only in what the helper's returned value is built from.
 */
function realPageSizeKey(string $method): array
{
    $trace = FixtureRunner::tracePaginationTerminal(
        'app/Http/Controllers/PageSizeEvidenceController.php',
        'App\\Http\\Controllers\\PageSizeEvidenceController',
        $method,
    );

    expect($trace['paginates'])->toBeTrue();

    return [$trace['pageSizeKey'], $trace['pageSizeDefault']];
}

it('recovers a page-size key from a clamp the helper class imports from a trait', function (): void {
    // PHP reports a trait-imported method as the using class's own, and reflection reports the trait's
    // file — so this recovers only if the read's file and its line come from the same source.
    expect(realPageSizeKey('clampedByTrait'))->toBe(['per_page', 15]);
})->group('fixture');

it('claims no page-size key for the endpoint whose size is fixed, whatever lines the trait occupies', function (): void {
    // `summarySize()` returns 20. The trait's `per_page` read sits at a line INSIDE that method's span (the
    // assertion below is what keeps that true), so a line number compared without its file would publish
    // `per_page` for an endpoint that pages twenty at a time no matter what the client asks.
    expect(realPageSizeKey('fixedSummary'))->toBe([null, null]);
})->group('fixture');

it('has the trait read and the fixed-size method at overlapping lines, which is what the case above needs', function (): void {
    // The fixture's own premise, asserted rather than assumed: if an edit pulls these apart, the test above
    // stops proving anything and this one says so.
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;

    $traitAst = $parser->parse((string) file_get_contents(FixtureRunner::path('app/Support/Concerns/ClampsPageSize.php'))) ?? [];
    $read = $finder->findFirst(
        $traitAst,
        static fn (Node $node): bool => $node instanceof Node\Expr\MethodCall
            && $node->name instanceof Node\Identifier
            && $node->name->toString() === 'integer',
    );

    $classAst = $parser->parse((string) file_get_contents(FixtureRunner::path('app/Support/TeamPageSize.php'))) ?? [];
    $fixed = $finder->findFirst(
        $classAst,
        static fn (Node $node): bool => $node instanceof Node\Stmt\ClassMethod
            && $node->name->toString() === 'summarySize',
    );

    expect($read)->toBeInstanceOf(Node::class)
        ->and($fixed)->toBeInstanceOf(Node::class)
        ->and($read->getStartLine())->toBeGreaterThanOrEqual($fixed->getStartLine())
        ->and($read->getStartLine())->toBeLessThanOrEqual($fixed->getEndLine());
})->group('fixture');

it('recovers a page-size key named in a local inside the helper, under whatever key it reads', function (): void {
    // `limit`, not `per_page`: the recovery is evidence-driven, and nothing in it matches a name.
    expect(realPageSizeKey('limited'))->toBe(['limit', 15]);
})->group('fixture');

it('claims no page-size key for a request key the helper reads to decide something else', function (string $method): void {
    // Both helpers read the request and both answer with a literal of their own. A guard that only counted
    // the keys in the callee's lines would publish a mode selector and a sort key as page sizes.
    expect(realPageSizeKey($method))->toBe([null, null]);
})->with([
    'a match subject' => ['byPreset'],
    'an if condition' => ['recentFirst'],
])->group('fixture');

it('widens a rule whose values are spread in, rather than publishing the half it can read', function (): void {
    // `Rule::in('any', ...$this->statuses())` states four legal values and writes one of them at the rule.
    // A reader that took the written half published `enum: ["any"]`, and a client generated from that
    // REJECTS every status the endpoint accepts. `->only(Open, ...$this->alsoAllowed())` is the same
    // truncation one layer in: a half-read narrowing drops a case the API allows.
    $trace = FixtureRunner::traceRules(
        'app/Http/Requests/SpreadChoicesRequest.php',
        'App\\Http\\Requests\\SpreadChoicesRequest',
        'rules',
    );

    $names = static fn (string $field): array => array_map(
        static fn (array $rule): string => $rule['name'],
        $trace['fields'][$field],
    );

    // The control: every value is written at the rule, so every value is published.
    expect($names('visibility'))->toBe(['required', 'in'])
        ->and($trace['fields']['visibility'][1]['parameters'])->toBe(['public', 'private']);

    // No `in` at all rather than a short one, and an enum that keeps every case the half-read `only()`
    // would have dropped.
    expect($names('status'))->toBe(['required'])
        ->and($names('priority'))->toBe(['nullable', 'enum'])
        ->and($trace['fields']['priority'][1]['parameters'])->toBe(['open', 'closed', 'draft']);

    // Widened, not unrecoverable: both fields DID recover rules, minus a constraint that was there to
    // recover — which is the one degradation nothing else reports.
    expect($trace['widened'])->toBe(['status', 'priority'])
        ->and($trace['unrecoverable'])->toBe([]);
})->group('fixture');

it('widens a rule whose values come from a call, in the shape an app reaches for first', function (): void {
    // The same truncation without a spread anywhere: `Rule::in('any', $this->fallbackStatus())` and
    // `->only([ListingStatus::Open, $this->alsoAllowed()])` each fold one argument to an `unknown`, and a
    // reader watching only for spreads published `in: ["any"]` and `enum: ["open"]` — a client generated
    // from either rejects what the endpoint accepts, and nothing said so.
    $trace = FixtureRunner::traceRules(
        'app/Http/Requests/UnreadChoicesRequest.php',
        'App\\Http\\Requests\\UnreadChoicesRequest',
        'rules',
    );

    $names = static fn (string $field): array => array_map(
        static fn (array $rule): string => $rule['name'],
        $trace['fields'][$field],
    );

    // The control: every value is written at the rule, so every value is published.
    expect($names('visibility'))->toBe(['required', 'in'])
        ->and($trace['fields']['visibility'][1]['parameters'])->toBe(['public', 'private']);

    // No `in` at all rather than a short one, and every enum case the half-read `only()` would have cut.
    expect($names('status'))->toBe(['required'])
        ->and($names('priority'))->toBe(['nullable', 'enum'])
        ->and($trace['fields']['priority'][1]['parameters'])->toBe(['open', 'closed', 'draft']);

    expect($trace['widened'])->toBe(['status', 'priority'])
        ->and($trace['unrecoverable'])->toBe([]);
})->group('fixture');

it('reads every spelling of an excluded value set as the not_in rule Laravel validates', function (): void {
    // `Rule::notIn(...)` builds a NotIn, which Laravel validates as the `not_in:` string it casts to, so all
    // four spellings exclude the same values. Values known only at runtime leave the exclusion off, which is
    // wider than the endpoint and true, and say so. `Rule::array([...])` is `array:...` the same way.
    $trace = FixtureRunner::traceRules(
        'app/Http/Requests/ExcludedValuesRequest.php',
        'App\\Http\\Requests\\ExcludedValuesRequest',
        'rules',
    );

    $rules = static fn (string $field): array => array_map(
        static fn (array $rule): array => [$rule['name'], $rule['parameters']],
        $trace['fields'][$field],
    );

    foreach (['handle', 'username', 'alias', 'nickname'] as $field) {
        expect($rules($field))->toBe([['required', []], ['string', []], ['not_in', ['admin', 'root']]], $field);
    }

    expect($rules('status'))->toBe([['required', []], ['string', []]])
        ->and($rules('team'))->toBe([['required', []], ['string', []]])
        ->and($rules('settings'))->toBe([['required', []], ['array', ['theme']]])
        ->and($rules('limits'))->toBe([['required', []], ['array', ['daily']]])
        ->and($trace['widened'])->toBe(['status', 'team'])
        ->and($trace['unread'])->toBe([])
        ->and($trace['opaque'])->toBe([])
        ->and($trace['unrecoverable'])->toBe([]);
})->group('fixture');

it('reads an enum case in a choice rule as the value Laravel compares, through the real engine', function (): void {
    // Laravel casts a case in In/NotIn with `enum_value()`: a backed case is its backing value, a pure one its
    // name. The engine keeps the case with its enum, read off PHPStan's type, so a constant aliasing a case is
    // that case and a plain constant on an enum is its value.
    $trace = FixtureRunner::traceRules(
        'app/Http/Requests/EnumCaseValuesRequest.php',
        'App\\Http\\Requests\\EnumCaseValuesRequest',
        'rules',
    );

    $choice = static function (string $field) use ($trace): array {
        $rule = $trace['fields'][$field][array_key_last($trace['fields'][$field])];

        return [$rule['name'], $rule['parameters'], $rule['note']];
    };

    expect($choice('status'))->toBe(['in', ['open', 'draft'], 'App\\Enums\\ListingStatus'])
        ->and($choice('state'))->toBe(['in', ['open', 'closed'], 'App\\Enums\\ListingStatus'])
        ->and($choice('stage'))->toBe(['in', ['open', 'closed'], 'App\\Enums\\ListingStatus'])
        ->and($choice('phase'))->toBe(['not_in', ['draft'], null])
        ->and($choice('step'))->toBe(['not_in', ['draft'], null])
        ->and($choice('any'))->toBe(['in', ['open', 'closed', 'draft'], 'App\\Enums\\ListingStatus'])
        ->and($choice('written'))->toBe(['in', ['open', 'closed'], null])
        ->and($choice('priority'))->toBe(['in', ['1', '3'], 'App\\Enums\\ListingPriority'])
        ->and($choice('fallback'))->toBe(['in', ['2'], 'App\\Enums\\ListingPriority'])
        ->and($choice('label'))->toBe(['in', ['priority'], null])
        ->and($choice('visibility'))->toBe(['in', ['Public'], 'App\\Enums\\ListingVisibility'])
        ->and($choice('mixed'))->toBe(['in', ['open', 'archived'], null])
        ->and($choice('only'))->toBe(['enum', ['open', 'draft'], 'App\\Enums\\ListingStatus'])
        ->and($choice('except'))->toBe(['enum', ['2', '3'], 'App\\Enums\\ListingPriority'])
        ->and($trace['widened'])->toBe([])
        ->and($trace['unread'])->toBe([])
        ->and($trace['opaque'])->toBe([]);
})->group('fixture');

it('reads an enum case default as the value the query binds, and an operator filter by its FilterOperator case', function (): void {
    // Spatie filters on a default as if it had been sent, and the query binds a case as its backing value.
    // A case bound to a helper's parameter default reaches the same reading through the return fold.
    $trace = FixtureRunner::traceQbEnrich(
        'app/Http/Controllers/ListingDefaultFilterController.php',
        'App\\Http\\Controllers\\ListingDefaultFilterController',
        'index',
    );

    $filters = array_map(
        static fn (array $filter): array => [$filter['name'], $filter['kind'], $filter['typeColumn'], $filter['hasDefault'], $filter['default']],
        $trace['filters'],
    );

    expect($filters)->toBe([
        ['status', 'exact', 'status', true, 'open'],
        ['previous_status', 'exact', 'previous_status', true, 'closed'],
        ['active', 'operator', 'active', false, null],
        ['title', 'operator', null, false, null],
    ])
        ->and($trace['unresolved'])->toBe([])
        ->and($trace['visitorDependencyBasenames'])->toBe(['ListingStatus.php']);
})->group('fixture');

it('leaves out a rule it cannot read that only refuses values, and gives up a field whose rule could loosen the rest', function (): void {
    // A custom rule object and a closure are run as checks, so without them `title` and `slug` are wider
    // than the endpoint and still true. `Rule::when(…, ['nullable'])` and a rule chosen by a ternary can be
    // `nullable` or `sometimes`, so the `string` beside them is not true on its own and the field is left
    // with no rules at all. `status` is
    // `(new Enum(…))->only([…])`, which reads as the factory chain that builds it.
    $trace = FixtureRunner::traceRules(
        'app/Http/Requests/UnreadRulesRequest.php',
        'App\\Http\\Requests\\UnreadRulesRequest',
        'rules',
    );

    $names = static fn (string $field): array => array_map(
        static fn (array $rule): string => $rule['name'],
        $trace['fields'][$field],
    );

    // The given-up fields keep their names with no rules, so they publish optional and unconstrained.
    expect(array_keys($trace['fields']))->toBe(['title', 'slug', 'status', 'summary', 'tier'])
        ->and($trace['fields']['summary'])->toBe([])
        ->and($trace['fields']['tier'])->toBe([])
        ->and($names('title'))->toBe(['required', 'string', 'max'])
        ->and($names('slug'))->toBe(['required', 'string'])
        ->and($names('status'))->toBe(['required', 'enum'])
        ->and($trace['fields']['status'][1]['parameters'])->toBe(['open', 'closed'])
        ->and($trace['unread'])->toBe(['title' => ['new App\\Rules\\NoProfanity'], 'slug' => ['a closure']])
        ->and($trace['opaque'])->toBe(['summary' => 'Rule::when(…)', 'tier' => 'a value this build cannot read'])
        ->and($trace['unrecoverable'])->toBe([])
        ->and($trace['widened'])->toBe([]);
})->group('fixture');

it('reads rules assembled in a variable with the same grammar, from the constant shape alone', function (): void {
    // The trace sees no returned array here, so the literal reading answers alone: the rule object is a
    // bare class and the conditional a ConditionalRules, and each is taken as the trace takes it.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Requests/AssembledRulesRequest.php',
        'App\\Http\\Requests\\AssembledRulesRequest',
        'rules',
    ));

    $shapes = new ShapeToRuleSet;
    $rules = $shapes->convert($analysis->returns[0]->type);

    expect(array_map(static fn (array $field): array => array_map(static fn ($rule): string => $rule->name, $field), $rules->fields))
        ->toBe(['title' => ['required', 'string', 'max']])
        ->and($shapes->unread())->toBe(['title' => ['new App\\Rules\\NoProfanity']])
        ->and($shapes->opaque())->toBe(['summary' => 'new Illuminate\\Validation\\ConditionalRules']);
})->group('fixture');

it('leaves a soft-delete filter unresolved when its key is not written at the call', function (): void {
    // Spatie documents `AllowedFilter::trashed()` as filtering on `trashed`, which is true of a call that
    // passed NO name. This one passes one it reads from config, so the endpoint accepts some other key and
    // publishing `trashed` names a query parameter it does not have.
    $trace = FixtureRunner::traceQbEnrich(
        'app/Http/Controllers/TrashedFilterController.php',
        'App\\Http\\Controllers\\TrashedFilterController',
        'index',
    );

    expect(array_map(static fn (array $filter): string => $filter['name'], $trace['filters']))->toBe(['status'])
        ->and($trace['unresolved'])->toHaveCount(1)
        ->and($trace['unresolved'][0])->toContain('TrashedFilterController.php');
})->group('fixture');

it('folds an inherited with() body into the members a root resource publishes beside its data', function (): void {
    // The subclass inherits with() from an abstract base, so the method is analysed in the BASE file
    // under the subclass's name — the ask the mapper makes — and the `(object)` cast of a hook's array
    // must come back as an object, not a list or a component.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Resources/EnvelopedResource.php',
        'App\\Http\\Resources\\ReleaseResource',
        'with',
    ));

    $engine = new StubTypeEngine(analyses: [
        EnvelopedFixtureResource::class.'::toArray' => ActionAnalysis::fromArray(FixtureRunner::analyze(
            'app/Http/Resources/ReleaseResource.php',
            'App\\Http\\Resources\\ReleaseResource',
            'toArray',
        )),
        EnvelopedFixtureResource::class.'::with' => $analysis,
    ]);
    $components = new ComponentRegistry;
    $schema = (new SchemaConverter([new JsonResourceSchema, ...DefaultTypeMappers::all()], $engine, $components))
        ->toSchema(new ClassT(EnvelopedFixtureResource::class))->schema;

    expect(array_keys($schema['properties']))->toBe(['data', 'meta', 'api_version'])
        ->and($schema['required'])->toBe(['data', 'meta', 'api_version'])
        ->and($schema['properties']['data'])->toBe(['$ref' => '#/components/schemas/ReleaseResource'])
        ->and($schema['properties']['meta'])->toBe(['type' => 'object'])
        ->and($schema['properties']['api_version']['type'])->toBe('string')
        // The members belong to the response: the component is toArray's shape alone.
        ->and(array_keys($components->schemas()['ReleaseResource']['properties']))->toBe(['id', 'name']);
})->group('fixture');

it('reads a with() branch returning [] as one adding nothing, so its members publish optional', function (): void {
    // The empty branch comes back as a keyless shape, which reads as a LIST — the mapper has to count
    // it as a site anyway, or `trace` would publish as a member every response carries.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Resources/TracedResource.php',
        'App\\Http\\Resources\\TracedResource',
        'with',
    ));

    $empty = array_filter($analysis->returns, static fn ($site): bool => $site->type instanceof ArrayShapeT && $site->type->fields === []);
    expect($analysis->returns)->toHaveCount(2)
        ->and($empty)->toHaveCount(1);

    $engine = new StubTypeEngine(analyses: [EnvelopedFixtureResource::class.'::with' => $analysis]);
    $schema = (new SchemaConverter([new JsonResourceSchema, ...DefaultTypeMappers::all()], $engine, new ComponentRegistry))
        ->toSchema(new ClassT(EnvelopedFixtureResource::class))->schema;

    expect(array_keys($schema['properties']))->toBe(['data', 'trace'])
        ->and($schema['required'])->toBe(['data']);
})->group('fixture');

it('reads both arms of a ternary toArray, requiring only the key both carry', function (): void {
    $engine = new StubTypeEngine(analyses: [
        MultiShapeResource::class.'::toArray' => ActionAnalysis::fromArray(FixtureRunner::analyze(
            'app/Http/Resources/CompactableResource.php',
            'App\\Http\\Resources\\CompactableResource',
            'toArray',
        )),
    ]);
    $components = new ComponentRegistry;
    (new SchemaConverter([new JsonResourceSchema, ...DefaultTypeMappers::all()], $engine, $components))
        ->toSchema(new ClassT(MultiShapeResource::class));

    $component = $components->schemas()['MultiShapeResource'];
    expect(array_keys($component['properties']))->toBe(['id', 'name'])
        ->and($component['required'])->toBe(['id']);
})->group('fixture');

it('publishes no with() member required when a with() branch returns request input', function (): void {
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Resources/CompactableResource.php',
        'App\\Http\\Resources\\CompactableResource',
        'with',
    ));

    // The `only()` branch must reach the mapper as a site it cannot read, not vanish from the list.
    $unshaped = array_filter($analysis->returns, static fn ($site): bool => ! $site->type instanceof ArrayShapeT);
    expect($analysis->returns)->toHaveCount(2)
        ->and($unshaped)->toHaveCount(1);

    $engine = new StubTypeEngine(analyses: [PartlyDynamicMetaResource::class.'::with' => $analysis]);
    $schema = (new SchemaConverter([new JsonResourceSchema, ...DefaultTypeMappers::all()], $engine, new ComponentRegistry))
        ->toSchema(new ClassT(PartlyDynamicMetaResource::class))->schema;

    expect(array_keys($schema['properties']))->toBe(['data', 'debug'])
        ->and($schema['required'])->toBe(['data']);
})->group('fixture');

it('publishes an (object) cast as the object it sends, keys and all', function (): void {
    // PHPStan types `(object) [...]` as an object shape intersected with stdClass. json_encode writes the
    // shape's keys as the object's members and stdClass adds none, so the members are the contract: an
    // empty cast is `{}`, a keyed one carries its keys, a key set on one branch only may be absent, and a
    // cast inside a cast or a list inside a cast keeps its own wire form.
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Resources/CastEnvelopeResource.php',
        'App\\Http\\Resources\\CastEnvelopeResource',
        'with',
    ));

    $engine = new StubTypeEngine(analyses: [EnvelopedFixtureResource::class.'::with' => $analysis]);
    $schema = (new SchemaConverter([new JsonResourceSchema, ...DefaultTypeMappers::all()], $engine, new ComponentRegistry))
        ->toSchema(new ClassT(EnvelopedFixtureResource::class))->schema;

    $object = ['type' => 'object'];
    expect($schema['properties']['meta'])->toBe($object)
        ->and($schema['properties']['links'])->toBe([
            'type' => 'object',
            'properties' => ['self' => ['type' => 'string']],
            'required' => ['self'],
        ])
        ->and($schema['properties']['paging']['properties']['cursor'])->toBe($object)
        ->and($schema['properties']['paging']['properties']['pages']['type'])->toBe('array')
        ->and($schema['properties']['paging']['required'])->toBe(['cursor', 'pages'])
        ->and(array_keys($schema['properties']['filters']['properties']))->toBe(['sort', 'q'])
        ->and($schema['properties']['filters']['required'])->toBe(['sort'])
        ->and(json_encode($schema))->not->toContain('allOf');
})->group('fixture');

it('publishes an empty (object) cast in a resource body as an object, never as the [] an emptied array is sent as', function (): void {
    // A resource filters the arrays in its body and sends one left keyless as `[]`, but it never looks
    // inside an object, so `(object) []` is `{}` on the wire and the schema must not admit an array.
    $engine = new StubTypeEngine(analyses: [
        EnvelopedFixtureResource::class.'::toArray' => ActionAnalysis::fromArray(FixtureRunner::analyze(
            'app/Http/Resources/CastEnvelopeResource.php',
            'App\\Http\\Resources\\CastEnvelopeResource',
            'toArray',
        )),
    ]);
    $components = new ComponentRegistry;
    (new SchemaConverter([new JsonResourceSchema, ...DefaultTypeMappers::all()], $engine, $components))
        ->toSchema(new ClassT(EnvelopedFixtureResource::class));

    expect($components->schemas()['ReleaseResource']['properties']['settings'])->toBe(['type' => 'object']);
})->group('fixture');

it('publishes the with() members of the collection a newCollection() override builds, through the real engine', function (): void {
    // The action names the framework's collection and the item mentions its collection nowhere; the
    // engine answers the override's class, and its with() body is read as the root envelope's members.
    // The fixture app's classes stand in by name for their mirrors here, which this process can load.
    $action = ActionAnalysis::fromArray(FixtureRunner::analyze(
        'app/Http/Controllers/ListedCollectionController.php',
        'App\\Http\\Controllers\\ListedCollectionController',
        'index',
    ));
    $mirror = static fn (string $fqcn): string => str_replace('App\\Http\\Resources\\', 'Docuccino\\Laravel\\Tests\\Fixtures\\ApiResources\\', $fqcn);
    $type = $action->returns[0]->type ?? null;
    expect($type)->toBeInstanceOf(ClassT::class);
    assert($type instanceof ClassT);
    $item = $type->typeArgs[0] ?? null;
    expect($item)->toBeInstanceOf(ClassT::class);
    assert($item instanceof ClassT);

    $engine = new StubTypeEngine(analyses: [
        ListedFixtureCollection::class.'::with' => ActionAnalysis::fromArray(FixtureRunner::analyze(
            'app/Http/Resources/ListedCollection.php',
            'App\\Http\\Resources\\ListedCollection',
            'with',
        )),
    ]);
    $schema = (new SchemaConverter([new JsonResourceSchema, ...DefaultTypeMappers::all()], $engine, new ComponentRegistry))
        ->toSchema(new ClassT($mirror($type->fqcn), [new ClassT($mirror($item->fqcn))]))->schema;

    expect($mirror($type->fqcn))->toBe(ListedFixtureCollection::class)
        ->and(array_keys($schema['properties']))->toBe(['data', 'meta', 'api_version'])
        ->and($schema['required'])->toBe(['data', 'meta', 'api_version'])
        ->and(array_keys($schema['properties']['meta']['properties']))->toBe(['listed_at']);
})->group('fixture');

it('proves a collection wraps a plain list only where every construction of it is handed one, through the real engine', function (string $method, string $collection, bool $plain): void {
    $trace = FixtureRunner::traceWrappedCollection(
        'app/Http/Controllers/ListedCollectionController.php',
        'App\\Http\\Controllers\\ListedCollectionController',
        $method,
        'App\\Http\\Resources\\'.$collection,
    );

    expect($trace['plain'])->toBe($plain);
})->with([
    'an Eloquent collection' => ['gazette', 'GazetteCollection', true],
    'an Eloquent collection transformed' => ['gazetteListed', 'GazetteCollection', true],
    'an array' => ['gazetteArray', 'GazetteCollection', true],
    'the base collection' => ['brief', 'BriefCollection', true],
    'a length-aware page' => ['gazettePages', 'GazetteCollection', false],
    'a cursor page' => ['digestPages', 'DigestCollection', false],
    'a simple page' => ['briefPages', 'BriefCollection', false],
    'a page built by hand, which no terminal names' => ['gazetteBuilt', 'GazetteCollection', false],
    'a collection the action never builds' => ['gazette', 'DigestCollection', false],
])->group('fixture');

it('publishes the with() members of the envelope a collection is sent in, through the real engine', function (): void {
    // The fixture app's classes stand in by name for their mirrors here, which this process can load.
    $analyse = static fn (string $collection, ?string $resource): ActionAnalysis => ActionAnalysis::fromArray($resource === null
        ? FixtureRunner::analyze('app/Http/Resources/'.$collection.'.php', 'App\\Http\\Resources\\'.$collection, 'with')
        : FixtureRunner::analyzeCallable('app/Http/Resources/'.$collection.'.php', 'App\\Http\\Resources\\'.$collection, 'with', param: '$this->resource', narrowType: $resource, every: true));
    $narrowed = static fn (string $mirror, string $resource): string => (new CallableRef('', $mirror, 'with', narrowType: $resource, narrowToEvery: true, narrowProperty: 'resource'))->symbol();
    $page = WrappedResource::PAGINATORS['length'];

    $engine = new StubTypeEngine(
        analyses: [
            GazetteFixtureCollection::class.'::with' => $analyse('GazetteCollection', null),
            DigestFixtureCollection::class.'::with' => $analyse('DigestCollection', null),
        ],
        callables: [
            $narrowed(GazetteFixtureCollection::class, WrappedResource::PLAIN) => $analyse('GazetteCollection', WrappedResource::PLAIN),
            $narrowed(GazetteFixtureCollection::class, $page) => $analyse('GazetteCollection', $page),
            $narrowed(DigestFixtureCollection::class, WrappedResource::PLAIN) => $analyse('DigestCollection', WrappedResource::PLAIN),
            $narrowed(DigestFixtureCollection::class, $page) => $analyse('DigestCollection', $page),
        ],
    );
    $convert = static function (string $collection, string $item, ?string $wraps) use ($engine): array {
        $converter = new SchemaConverter([new JsonResourceSchema, ...DefaultTypeMappers::all()], $engine, new ComponentRegistry);
        $type = new ClassT($collection, [new ClassT($item)]);

        return $wraps === null ? $converter->toSchema($type)->schema : WrappedResource::during($converter, $wraps, static fn () => $converter->toSchema($type))->schema;
    };

    // Unknown, both branches count; a plain list takes the branch adding meta on every request; a page,
    // the one handing back the framework's members, which adds none the analyser can read.
    expect($convert(GazetteFixtureCollection::class, GazetteFixtureResource::class, null)['required'])->toBe(['data'])
        ->and($convert(GazetteFixtureCollection::class, GazetteFixtureResource::class, WrappedResource::PLAIN)['required'])->toBe(['data', 'meta'])
        ->and(array_keys($convert(GazetteFixtureCollection::class, GazetteFixtureResource::class, $page)['properties']))->toBe(['data']);

    // A plain branch that sends meta on some requests only still publishes it optional, with its own keys.
    $digest = $convert(DigestFixtureCollection::class, DigestFixtureResource::class, WrappedResource::PLAIN);
    expect($digest['required'])->toBe(['data'])
        ->and(array_keys($digest['properties']['meta']['properties']))->toBe(['count'])
        ->and($convert(DigestFixtureCollection::class, DigestFixtureResource::class, $page)['required'])->toBe(['data', 'meta']);
})->group('fixture');
