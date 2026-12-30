<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\ArticleJsonApiResource;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\ArticleResource;
use Docuccino\Laravel\Tests\Fixtures\ParameterFacts\DeclaredParametersController;
use Docuccino\Laravel\Tests\Fixtures\ParameterFacts\FoundParametersController;
use Docuccino\Laravel\Tests\Fixtures\ParameterFacts\LaterRulesExtension;
use Docuccino\Laravel\Tests\Fixtures\ParameterFacts\ObjectFilterExtension;
use Docuccino\Laravel\Tests\Fixtures\ParameterFacts\ReplacedObjectController;
use Docuccino\Laravel\Tests\Fixtures\RouteBindings\BindingController;
use Docuccino\Laravel\Tests\Fixtures\RouteConstraints\ConstraintController;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\WrappedData;
use Docuccino\Laravel\Tests\Fixtures\TimacdonaldJsonApi\TimacdonaldArticleResource;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Router;
use Workbench\App\Http\Controllers\RequestHeadersController;

/*
 * The parameters of an operation, written as a bundle and read back: the same document and the same diagnostics,
 * whoever found each part of one and whatever it overruled.
 */
beforeEach(function (): void {
    $page = new ClassT(AnonymousResourceCollection::class, [new ClassT(ArticleResource::class)]);
    $analyses = [];
    foreach ([
        'resource' => new ClassT(ArticleJsonApiResource::class),
        'package' => new ClassT(TimacdonaldArticleResource::class),
        'data' => new ClassT(WrappedData::class),
        'paged' => $page,
        'byCursor' => $page,
    ] as $action => $returns) {
        $analyses[FoundParametersController::class.'::'.$action] = new ActionAnalysis(returns: [new ReturnSite($returns, new SourceLocation(''))]);
    }
    $trace = static fn (string $chain): Closure => TraceScript::forChain($chain, Builder::class, variableTypes: ['request' => new ClassT(Request::class)]);
    $reads = [];
    foreach (['trace', 'pinned', 'quiet'] as $action) {
        $reads[RequestHeadersController::class.'::'.$action] = TraceScript::forMethod(
            (string) (new ReflectionClass(RequestHeadersController::class))->getFileName(),
            RequestHeadersController::class,
            $action,
            ['request' => new ClassT(Request::class)],
        );
    }
    app()->instance(TypeEngine::class, WorkbenchEngine::make(analysisOverrides: $analyses, traceOverrides: [
        FoundParametersController::class.'::paged' => $trace("\$q->paginate(\$request->integer('per_page', 50))"),
        FoundParametersController::class.'::byCursor' => $trace("\$q->cursorPaginate(\$request->integer('per_page', 10))"),
        ...$reads,
    ]));

    /** @var Router $router */
    $router = app('router');
    // Typed by what is bound, by a constraint, by both in turn, and by neither.
    $router->get('api/path/statuses/{status}', [BindingController::class, 'status']);
    $router->get('api/path/priorities/{priority}', [BindingController::class, 'priority']);
    $router->get('api/path/widgets/{widget}', [BindingController::class, 'widget'])->withTrashed();
    $router->get('api/path/blanks/{blank}', [BindingController::class, 'blank'])->whereUuid('blank');
    $router->get('api/path/pinned/{blank}', [BindingController::class, 'pinnedBlank']);
    $router->get('api/path/numbers/{item}', [ConstraintController::class, 'item'])->whereNumber('item');
    $router->get('api/path/states/{item}', [ConstraintController::class, 'item'])->whereIn('item', ['draft', 'published']);
    $router->get('api/path/versions/{item}', [ConstraintController::class, 'item'])->whereIn('item', ['v1.0', 'v2.0']);
    $router->get('api/path/declared/{item}', [ConstraintController::class, 'declared'])->whereNumber('item');
    $router->get('api/path/described/{item}', [ConstraintController::class, 'described'])->whereAlpha('item');
    $router->get('api/path/pages/{item?}', [ConstraintController::class, 'item'])->defaults('item', 'home');
    // Declared by attributes: each action once with a `filter` that is one object, and once with none.
    Docuccino::extend(ObjectFilterExtension::class);
    foreach (['plain', 'objects'] as $filter) {
        $router->get("api/declared/{$filter}/every/{item}", [DeclaredParametersController::class, 'every']);
        $router->get("api/declared/{$filter}/both", [DeclaredParametersController::class, 'both']);
        $router->get("api/declared/{$filter}/neither", [DeclaredParametersController::class, 'neither']);
    }
    foreach (['thenObject', 'thenObjectAlone', 'thenString', 'thenUnion'] as $action) {
        $router->get("api/declared/objects/{$action}", [ReplacedObjectController::class, $action]);
    }

    // Found of what each returns, and said more of afterwards.
    Docuccino::extend(LaterRulesExtension::class);
    foreach (['resource', 'package', 'data', 'paged', 'byCursor'] as $action) {
        $router->get("api/found/{$action}", [FoundParametersController::class, $action]);
    }

    // Read off the request, beside one an author pins, one ignored, and one that overrules something.
    $router->get('api/headers/traced/{dynamic}', [RequestHeadersController::class, 'trace']);
    $router->get('api/headers/pinned', [RequestHeadersController::class, 'pinned']);
    $router->get('api/headers/quiet', [RequestHeadersController::class, 'quiet']);
    $router->get('api/headers/declared/{item}', [ConstraintController::class, 'declared']);

    $documents = [];
    foreach (['path', 'declared', 'found', 'headers'] as $key) {
        $documents[$key] = ['info' => ['title' => $key, 'version' => '1.0.0'], 'routes' => ['include' => ["api/{$key}/*"], 'exclude' => ['api/declared/objects/*']]];
    }
    $documents['objects'] = [
        'info' => ['title' => 'objects', 'version' => '1.0.0'],
        'routes' => ['include' => ['api/declared/objects/*']],
        'representation' => ['filters' => 'deepObject'],
    ];
    setDocuments($documents);
});

/** Lower this as the neutral words come to say more. A `type` is what an adapter in another language can state too. */
it('sends few types whole, and each for a reason that is known', function (): void {
    $literal = [];
    $typed = 0;
    foreach (['path', 'declared', 'objects', 'found', 'headers'] as $key) {
        foreach (json_decode(BundledBuild::collect($key)[0], true)['operations'] as $operation) {
            foreach ($operation['facts'] as $fact) {
                $typed += isset($fact['type']) || isset($fact['schema']) ? 1 : 0;
                if (isset($fact['schema'])) {
                    $literal[json_encode($fact['schema'])] = true;
                }
            }
        }
    }

    expect($typed)->toBeGreaterThan(50)
        ->and(array_keys($literal))->toBe([
            // Members of an object written in place.
            '{"type":"object","properties":{"x":{"type":"integer"},"y":{"type":"integer"}},"required":["x"]}',
        ]);
});

afterEach(function (): void {
    removeFragmentCacheDirs('parameter-facts');
});

it('builds the same document from its facts, cold, warm and in parallel', function (string $key, array $finders): void {
    expectSameFromBundle($key, 'parameter-facts', $finders);
})->with([
    'of a path' => ['path', ['route-binding.untyped', 'route-constraint.unportable']],
    'declared by an author' => ['declared', []],
    'declared by an author of an object' => ['objects', []],
    'found of what an action returns' => ['found', []],
    'read off a request' => ['headers', []],
]);

/** Without this the test above would pass on a stand-in that ignored what it was given. */
it('builds another document from a bundle with none of the facts', function (string $key, string $producer): void {
    [$json, $direct] = BundledBuild::collect($key);
    $bundle = json_decode($json);
    $taken = 0;
    foreach ($bundle->operations as $operation) {
        $kept = array_values(array_filter($operation->facts, static fn (stdClass $fact): bool => $fact->fact !== 'parameter' || $fact->producer !== $producer));
        $taken += count($operation->facts) - count($kept);
        $operation->facts = $kept;
    }

    // A path parameter that nothing requires any more is a problem, so none is looked for.
    BundledBuild::standIn(BundledBuild::read((string) json_encode($bundle), $key));

    expect($taken)->toBeGreaterThan(0)
        ->and((new UirEmitter)->emit(generateDocument(key: $key)->document))->not->toBe($direct[0]);
})->with([
    'found of a binding or a constraint' => ['path', 'inference'],
    'found of the path alone' => ['path', 'fallback'],
    'declared by an author' => ['declared', 'attribute'],
    'of a JSON:API resource, and of its pages' => ['found', 'integration:api-resources'],
    'of a JSON:API resource of the package' => ['found', 'integration:timacdonald-json-api'],
    'of the parts of a data object' => ['found', 'integration:spatie-data'],
    'of a header that is read' => ['headers', 'integration:request'],
]);

/** The first declaration of a part is the one published, and the trail lists what it overruled as it was written. */
it('keeps what a class says beneath what its action says', function (): void {
    // Both written before either is read back, since reading one stands in for whatever finds the parameters.
    $bundles = ['plain' => BundledBuild::collect('declared')[0], 'objects' => BundledBuild::collect('objects')[0]];
    $both = static fn (string $key, string $filter): array => paramsByName(json_decode(BundledBuild::from($bundles[$filter], $key)[0], true)['paths']["/api/declared/{$filter}/both"]['get']);
    $plain = $both('declared', 'plain');
    $objects = $both('objects', 'objects');
    $overrode = static fn (array $of): array => array_map(
        static fn (array $entry): array => [$entry['field'], $entry['value'] ?? null],
        $of['x-docuccino']['provenance'][0]['overrode'],
    );

    expect($plain['state'])->toMatchArray(['description' => 'Of the action.', 'required' => false])
        ->and($plain['state']['schema'])->toMatchArray(['type' => 'string', 'format' => 'uuid', 'default' => 3])
        ->and($overrode($plain['state']))->toBe([['required', true], ['description', 'Of the class.']])
        ->and($overrode($plain['state']['schema']))->toBe([['type', 'integer']])
        ->and($plain['X-Tenant'])->toMatchArray(['description' => 'Of the action.', 'required' => false])
        ->and($overrode($plain['X-Tenant']))->toBe([['required', true], ['description', 'Of the class.']])
        ->and($objects)->not->toHaveKey('filter[status]')
        ->and($objects['filter']['schema']['properties']['status'])->toMatchArray(['type' => 'string', 'description' => 'Of the action.', 'example' => 'draft'])
        // One list holds every member that is required, and the action takes this one off it.
        ->and($objects['filter']['schema'])->not->toHaveKey('required');
});

/** What replaces an object takes its members away, and leaves standing which of them the author requires. */
it('lets an object declared after its members replace them', function (string $action, array $schema): void {
    [$json, $direct] = BundledBuild::collect('objects');
    foreach ([$direct[0], BundledBuild::from($json, 'objects')[0]] as $document) {
        $filter = paramsByName(json_decode($document, true)['paths']["/api/declared/objects/{$action}"]['get'])['filter']['schema'];
        unset($filter['x-docuccino'], $filter['properties']['status']['x-docuccino']);

        expect($filter)->toEqual($schema);
    }
})->with([
    'an object' => ['thenObjectAlone', ['type' => 'object', 'properties' => ['x' => ['type' => 'integer'], 'y' => ['type' => 'integer']], 'required' => ['x', 'status']]],
    'an object, and a member again' => ['thenObject', ['type' => 'object', 'properties' => ['status' => []], 'required' => ['x', 'kept']]],
    'text' => ['thenString', ['type' => 'string', 'required' => ['status']]],
    'either of two types' => ['thenUnion', ['anyOf' => [['type' => 'integer'], ['type' => 'string']], 'required' => ['status']]],
]);

it('keeps what was found first over a rule found later, and its default where the rule refuses it', function (): void {
    $paths = json_decode(BundledBuild::from(BundledBuild::collect('found')[0], 'found')[0], true)['paths'];
    $of = static fn (string $action): array => paramsByName($paths["/api/found/{$action}"]['get']);
    $overrode = static fn (array $parameter): array => array_column($parameter['x-docuccino']['provenance'][0]['overrode'], 'field');

    foreach ([[$of('resource'), 'include'], [$of('resource'), 'fields'], [$of('data'), 'include'], [$of('data'), 'only']] as [$parameters, $name]) {
        expect($parameters[$name]['required'])->toBeFalse()
            ->and($overrode($parameters[$name]))->toBe(['description', 'required']);
    }
    expect($overrode($of('paged')['per_page']))->toBe(['required', 'description'])
        // The server still pages by 50, which is no value a request may send.
        ->and($of('paged')['per_page']['schema'])->not->toHaveKey('default')
        ->and($of('paged')['per_page']['description'])->toBe("Number of items per page.\n\nDefaults to `50`.")
        ->and($of('byCursor')['per_page']['schema']['default'])->toBe(10)
        ->and($of('byCursor')['cursor']['schema']['type'])->toBe('string')
        ->and($of('package')['include'])->toMatchArray(['description' => "Of the action.\n\nValues are separated by `,`.", 'required' => true]);
});

/** What is taken away is gone from the facts, so stating them again in order makes the same parameters. */
it('makes the same parameters from the facts an operation is left with', function (): void {
    $directory = fragmentCacheDir('parameter-facts');
    BundledBuild::types(static fn (): GenerationResult => generateDocument(key: 'declared'));
    $replayed = [];
    foreach (glob($directory.'/*.json') ?: [] as $file) {
        $fragment = json_decode((string) file_get_contents($file), true)['fragment'];
        if (str_contains($fragment['path'], 'every')) {
            continue;
        }

        $operation = new OperationDraft;
        foreach ($fragment['facts'] as $index => $fact) {
            $problems = new ValueReader;
            $operation->state(FactReader::read($fact, "facts[{$index}]", $problems));
            expect($problems->problems())->toBe([]);
        }
        $replayed[basename($fragment['path'])] = $operation->parameterKeys();

        expect($operation->freeze()->toArray()['parameters'])->toEqual($fragment['operation']['parameters']);
    }

    ksort($replayed);

    expect($replayed)->toBe([
        'both' => ['cookie:theme', 'header:X-Tenant', 'query:filter[status]', 'query:state'],
        'neither' => ['cookie:theme'],
    ]);
});

/** What a value a request may send is has to be the same set, however the fact of it was written. */
it('states a closed set of values whole, and no set it could not read', function (): void {
    $facts = [];
    foreach (json_decode(BundledBuild::collect('path')[0], true)['operations'] as $operation) {
        $facts[basename(dirname($operation['path']))] = $operation['facts'];
    }
    $text = ['kind' => 'scalar', 'scalar' => 'string'];

    expect(array_column($facts['states'], 'type'))->toBe([$text])
        ->and(array_merge(...array_column($facts['states'], 'constraints')))->toBe([['is' => 'oneOf', 'values' => ['draft', 'published'], 'closed' => true]])
        // The router also answers `v1x0`, so these two are not all it accepts.
        ->and(array_column($facts['versions'], 'type'))->toBe([$text])
        ->and(array_merge(...array_column($facts['versions'], 'constraints')))->toBe([])
        ->and(array_column($facts['statuses'], 'type'))->toBe([['kind' => 'ref', 'type' => 'WidgetStatus']]);
});
