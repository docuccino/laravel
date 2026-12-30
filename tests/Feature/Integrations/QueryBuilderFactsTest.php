<?php

declare(strict_types=1);

use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderConfig;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderParametersExtension;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\StatedListController;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Workbench\App\Http\Requests\FilterWindowRequest;

/*
 * What a Query Builder accepts, written as a bundle and read back: the same document and the same diagnostics,
 * with each filter a parameter of its own and with all of them in one object.
 */
beforeEach(function (): void {
    $actions = ['filters', 'lists', 'partly', 'without'];
    $rules = new ArrayShapeT(array_map(
        static fn (string $key, string $rule): ArrayShapeField => new ArrayShapeField($key, new LiteralT($rule)),
        array_keys((new FilterWindowRequest)->rules()),
        (new FilterWindowRequest)->rules(),
    ));
    app()->instance(TypeEngine::class, WorkbenchEngine::make(analysisOverrides: [
        FilterWindowRequest::class.'::rules' => new ActionAnalysis(returns: [new ReturnSite($rules, new SourceLocation(''))]),
    ], traceOverrides: array_combine(
        array_map(static fn (string $action): string => StatedListController::class.'::'.$action, $actions),
        array_map(static fn (string $action): Closure => TraceScript::forMethod(
            (string) (new ReflectionClass(StatedListController::class))->getFileName(),
            StatedListController::class,
            $action,
            ['request' => new ClassT(Request::class)],
            'Spatie\\QueryBuilder\\QueryBuilder',
        ), $actions),
    )));

    /** @var Router $router */
    $router = app('router');
    $documents = [];
    foreach (['bracketed', 'deepObject'] as $representation) {
        foreach ($actions as $action) {
            $router->get("api/{$representation}/{$action}", [StatedListController::class, $action]);
        }
        $documents[$representation] = [
            'info' => ['title' => $representation, 'version' => '1.0.0'],
            'routes' => ['include' => ["api/{$representation}/*"]],
            'representation' => ['filters' => $representation],
        ];
    }
    setDocuments($documents);
});

afterEach(function (): void {
    removeFragmentCacheDirs('query-builder-facts');
});

/** @return array<string, array<string, mixed>> */
$parameters = static fn (string $document, string $key, string $action): array => paramsByName(json_decode($document, true)['paths']["/api/{$key}/{$action}"]['get']);

it('builds the same document from its facts, cold, warm and in parallel', function (string $key): void {
    expectSameFromBundle($key, 'query-builder-facts');
})->with(['bracketed', 'deepObject']);

it('builds the same document from its facts under other settings of the package', function (string $key, array $settings, int $major): void {
    app()->bind(QueryBuilderParametersExtension::class, static fn (): QueryBuilderParametersExtension => new QueryBuilderParametersExtension(QueryBuilderConfig::fromArray($settings, $major)));
    [$json, $direct] = BundledBuild::collect($key);

    expect(BundledBuild::from($json, $key))->toBe($direct);
})->with(['bracketed', 'deepObject'])->with([
    'names of its own' => [['parameters' => ['filter' => 'where', 'sort' => 'order', 'include' => 'with', 'fields' => 'only']], 7],
    'no names at all' => [['parameters' => ['filter' => null]], 7],
    'another delimiter' => [['delimiter' => '|'], 7],
    'no delimiter' => [['delimiter' => ''], 7],
    'an older release, which reads another grammar' => [['delimiter' => ','], 6],
]);

/** Without this the tests above would pass on a stand-in that ignored what it was given. */
it('builds another document from a bundle with none of the facts', function (string $key): void {
    [$json, $direct] = BundledBuild::collect($key);
    $bundle = json_decode($json);
    foreach ($bundle->operations as $operation) {
        $operation->facts = array_values(array_filter($operation->facts, static fn (stdClass $fact): bool => $fact->producer !== 'integration:query-builder'));
    }
    BundledBuild::standIn(BundledBuild::read((string) json_encode($bundle), $key));

    expect((new UirEmitter)->emit(generateDocument(key: $key)->document))->not->toBe($direct[0]);
})->with(['bracketed', 'deepObject']);

/** How a document puts the members of a parameter together is its own business, so no fact may differ by it. */
it('states the same facts whichever way the document publishes them', function (): void {
    $of = static fn (string $key): array => array_map(
        static fn (array $operation): array => array_values(array_filter($operation['facts'], static fn (array $fact): bool => $fact['fact'] === 'parameter')),
        json_decode(BundledBuild::collect($key)[0], true)['operations'],
    );

    expect(count(array_merge(...$of('bracketed'))))->toBeGreaterThan(25)
        ->and($of('bracketed'))->toBe($of('deepObject'));
});

it('states a list as the values a request may send, and leaves it open where one was not read', function (string $key) use ($parameters): void {
    [$json, $direct] = BundledBuild::collect($key);
    $facts = [];
    foreach (json_decode($json, true)['operations'] as $operation) {
        foreach ($operation['facts'] as $fact) {
            $facts[basename($operation['path'])][($fact['memberOf'] ?? '').'.'.($fact['name'] ?? '')] ??= $fact;
        }
    }
    $string = ['kind' => 'scalar', 'scalar' => 'string'];
    $list = static fn (array $values, array $descriptions = []): array => ['kind' => 'list', 'items' => $string, 'itemConstraints' => [
        ['is' => 'oneOf', 'values' => $values, 'closed' => true, ...($descriptions === [] ? [] : ['descriptions' => $descriptions])],
    ]];

    ['lists' => $lists, 'partly' => $partly, 'filters' => $filters] = $facts;
    expect($lists['.sort']['type'])->toBe($list(['score', '-score', 'begins', '-begins']))
        ->and($lists['.sort'])->toMatchArray(['delimiter' => ',', 'default' => ['-begins', 'score'], 'presence' => 'optional'])
        ->and($lists['.include']['type']['itemConstraints'][0])->toMatchArray(['is' => 'oneOf', 'values' => ['beacon', 'beaconCount', 'beaconExists'], 'closed' => true])
        ->and($lists['.include']['delimiter'])->toBe(',')
        // `fields=id` and `fields[_]=id` ask for the same.
        ->and($lists['fields._'])->toMatchArray(['type' => $list(['id', 'score']), 'keyOptional' => true, 'delimiter' => ','])
        ->and($lists['fields.beacons'])->toMatchArray(['type' => $list(['id']), 'delimiter' => ','])
        ->and($filters['filter.status'])->toMatchArray(['delimiter' => ',', 'default' => ['draft', 'published']])
        ->and($filters['filter.status']['type'])->toMatchArray(['kind' => 'list'])
        ->and($filters['filter.trashed']['constraints'])->toBe([['is' => 'oneOf', 'values' => ['with', 'only'], 'closed' => true]]);
    // No name a client gives a value is in them: those are the core's to derive.
    expect(json_encode($lists))->not->toContain('varnames')
        ->and($parameters($direct[0], $key, 'lists')['sort']['schema']['items'])->toMatchArray([
            'enum' => ['score', '-score', 'begins', '-begins'],
            'x-enum-varnames' => ['Score', 'ScoreDesc', 'Begins', 'BeginsDesc'],
        ]);
    foreach (['.sort', '.include'] as $open) {
        expect($partly[$open]['type'])->toBe($string)
            ->and(array_column($partly[$open]['constraints'], 'is'))->toBe(['note'])
            ->and($partly[$open])->not->toHaveKey('delimiter');
    }
})->with(['bracketed', 'deepObject']);

/** A name that is ignored comes back from a replay of the facts unless what was stated of it goes too. */
it('takes an ignored filter away and its facts with it', function (string $key, array $published) use ($parameters): void {
    [$json, $direct] = BundledBuild::collect($key);
    expect(BundledBuild::from($json, $key)[0])->toBe($direct[0]);

    $directory = fragmentCacheDir('query-builder-facts');
    BundledBuild::types(static fn (): GenerationResult => generateDocument(key: $key));
    $facts = [];
    foreach (glob($directory.'/*.json') ?: [] as $file) {
        $fragment = json_decode((string) file_get_contents($file), true)['fragment'];
        $facts[$fragment['path']] = $fragment['facts'];
    }
    $left = array_filter($facts["/api/{$key}/without"], static fn (array $fact): bool => $fact['fact'] === 'parameter');
    $without = $parameters($direct[0], $key, 'without');

    expect(array_keys($without))->toEqualCanonicalizing($published)
        ->and(array_keys($without['filter']['schema']['properties'] ?? []))->toBe($key === 'deepObject' ? ['window'] : [])
        ->and(array_values(array_map(static fn (array $fact): string => $fact['name'], $left)))->toBe(['filter', 'window', 'page', 'filter[window][to]']);
})->with([
    'each a parameter' => ['bracketed', ['filter[window]', 'filter[window][to]', 'page']],
    'all in one object' => ['deepObject', ['filter', 'page']],
]);
