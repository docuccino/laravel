<?php

declare(strict_types=1);

use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Extensions\BuiltIn\AttributeOverridesExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\FactType;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\BuildWorkers;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Laravel\Config\BuildConfig;
use Docuccino\Laravel\Config\DocumentConfigFactory;
use Docuccino\Laravel\Pipeline\DocumentGenerator;
use Docuccino\Laravel\Tests\Fixtures\OperationFacts\StatedOperationController;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\BundledOverridesExtension;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;

/*
 * What is said of an operation as a whole, written as a bundle and read back: the same document and the same
 * diagnostics, whoever said each part and whatever it overruled.
 */
beforeEach(function (): void {
    app()->instance(TypeEngine::class, WorkbenchEngine::make());

    /** @var Router $router */
    $router = app('router');
    foreach (['everything', 'docblock', 'reason', 'nothing'] as $action) {
        $router->get('api/stated/'.$action, [StatedOperationController::class, $action]);
    }
    $router->post('api/stated/filled', [StatedOperationController::class, 'filled'])->name('stated.filled');
    $router->match(['GET', 'POST'], 'api/stated/either', [StatedOperationController::class, 'everything']);

    setDocuments(['stated' => ['info' => ['title' => 'Stated', 'version' => '1.0.0'], 'routes' => ['include' => ['api/stated/*']]]]);
});

afterEach(function (): void {
    removeFragmentCacheDirs('operation-facts');
});

it('says of each operation what its author said', function (): void {
    $paths = json_decode(BundledBuild::from(BundledBuild::collect('stated')[0], 'stated')[0], true)['paths'];

    expect($paths['/api/stated/everything']['get'])->toMatchArray([
        'operationId' => 'listStated',
        'summary' => 'Lists them.',
        'description' => "Every one of them.\n\n- newest first\n\n**Deprecated:** Said in the attribute.",
        'tags' => ['First', 'Second'],
        'deprecated' => true,
        'x-internal' => true,
    ])->and($paths['/api/stated/docblock']['get'])->toMatchArray([
        'summary' => 'Only a docblock.',
        'description' => "With a description.\n\n**Deprecated:** Use the other.",
        'deprecated' => true,
    ])->and($paths['/api/stated/reason']['get']['description'])->toBe("The reason goes beneath this.\n\n**Deprecated:** It is slow.")
        ->and($paths['/api/stated/filled']['post']['requestBody']['description'])->toBe('Send the whole of it.')
        ->and($paths['/api/stated/filled']['post']['operationId'])->toBe('stated.filled')
        ->and($paths['/api/stated/nothing']['get'])->not->toHaveKeys(['summary', 'description', 'deprecated', 'x-internal']);
});

it('builds the same document from its facts, cold, warm and in parallel', function (): void {
    expectSameFromBundle('stated', 'operation-facts');
});

/** Without this the test above would pass on a stand-in that ignored what it was given. */
it('builds another document from another bundle', function (Closure $change): void {
    [$json, $direct] = BundledBuild::collect('stated');
    $bundle = json_decode($json);
    $operation = array_values(array_filter($bundle->operations, static fn (stdClass $each): bool => $each->path === '/api/stated/everything'))[0];
    $before = serialize($operation);
    $change($operation->facts);

    expect(serialize($operation))->not->toBe($before)
        ->and(BundledBuild::from((string) json_encode($bundle), 'stated')[0])->not->toBe($direct[0]);
})->with([
    'with no facts' => [function (array &$facts): void {
        $facts = [];
    }],
    'with no docblock, which is all overruled' => [function (array &$facts): void {
        array_shift($facts);
    }],
    'with another id' => [fn (array &$facts) => $facts[2]->operationId = 'other'],
    'with a tag fewer' => [fn (array &$facts) => array_pop($facts[2]->tags)],
    'with the other tag first' => [fn (array &$facts) => $facts[2]->tags = array_reverse($facts[2]->tags)],
    'that is not internal' => [fn (array &$facts) => $facts[2]->internal = false],
    'with another summary' => [fn (array &$facts) => $facts[3]->summary = 'Other.'],
    'with another description' => [fn (array &$facts) => $facts[3]->description = 'Other.'],
    'with its layers the other way up' => [function (array &$facts): void {
        $facts[0]->layer = 'attribute';
    }],
]);

/** Its facts say the same whether they were stated here, in a worker, or on an earlier run. */
it('keeps the same facts for every operation, however it was built', function (): void {
    $kept = static function (): array {
        BundledBuild::types(static fn (): GenerationResult => generateDocument(key: 'stated'));
        $facts = [];
        foreach (glob(app(BuildConfig::class)->cache()['path'].'/*.json') ?: [] as $file) {
            $fragment = json_decode((string) file_get_contents($file), true)['fragment'];
            $facts[$fragment['method'].' '.$fragment['path']] = $fragment['facts'];
        }
        ksort($facts);

        return $facts;
    };

    $stated = array_column(array_map(
        static fn (array $operation): array => [strtolower($operation['method']).' '.$operation['path'], $operation['facts']],
        json_decode(BundledBuild::collect('stated')[0], true)['operations'],
    ), 1, 0);
    ksort($stated);

    fragmentCacheDir('operation-facts');
    expect($stated)->toHaveCount(7)
        ->and($kept())->toBe($stated);

    expectSameInWorkers('operation-facts', $kept, $stated);
});

/** The two share one store, and neither may answer for the other. */
it('keeps facts only for the build that asks for them, whichever came first', function (string $key, int $workers, array $order): void {
    if ($workers > 1 && ! BuildWorkers::forkable()) {
        $this->markTestSkipped('Forking needs the pcntl and posix extensions.');
    }
    $build = static function (bool $asked) use ($key): array {
        $kept = [];
        $keep = static function (array $fragments, ComponentRegistry $components) use (&$kept): array {
            // A webhook states no facts, so it has none to keep.
            foreach (array_filter($fragments, static fn (OperationFragment $fragment): bool => ! $fragment->webhook) as $fragment) {
                // As they are published: which slot a type was filed in turns on the build, and a stored one is all arrays.
                $published = array_map(static fn (array $fact): array => FactType::renamedIn($fact, $components->schemaRenames()), $fragment->facts ?? []);
                $kept[$fragment->routeSignature] = $fragment->facts === null ? null : json_decode((string) json_encode($published), true);
            }

            return $fragments;
        };
        $config = app(DocumentConfigFactory::class)->make($key, documentSettings($key), 'skeleton');
        $result = app(DocumentGenerator::class)->generate($config, app(TypeEngine::class), assembling: $asked ? $keep : null);

        // Nor has a route that could not be built, which is never stored either.
        foreach ($result->diagnostics as $diagnostic) {
            if ($diagnostic->code === 'route.build-failed') {
                unset($kept[$diagnostic->routeSignature]);
            }
        }

        return [[(new UirEmitter)->emit($result->document), diagnosticRecords($result->diagnostics)], $kept];
    };
    [$expected, $facts] = $build(true);
    expect($facts)->not->toBe([])->each->toBeArray()->not->toBe([]);

    $started = [];
    $directory = fragmentCacheDir('operation-facts');
    $stored = [];
    foreach ($order as $asked) {
        [[$published, $kept], $started[]] = inWorkers($workers, static fn (): array => $build($asked));
        expect($published)->toBe($expected)
            ->and($kept)->toBe($asked ? $facts : []);

        $entries = array_map(static fn (string $file): array => json_decode((string) file_get_contents($file), true)['fragment'], glob($directory.'/*.json') ?: []);
        $entries = array_filter($entries, static fn (array $fragment): bool => ! $fragment['webhook']);
        $stored[] = array_count_values(array_map(static fn (array $fragment): string => array_key_exists('facts', $fragment) ? 'with' : 'without', $entries));
    }

    // An entry of each operation for each kind of build, written by its first and read by the rest.
    $all = count($facts);
    $first = $order[0] ? ['with' => $all] : ['without' => $all];
    expect($stored[0])->toBe($first)
        ->and($stored[1])->toBe($first)
        ->and($stored[2])->toEqual(['with' => $all, 'without' => $all])
        ->and($stored[3])->toBe($stored[2])
        // The last build is warm, so what it starts is not for operations; only the first of each kind starts more.
        ->and(array_map(static fn (int $each): int => $each - $started[4], $started))->toBe($workers > 1 ? [$workers, 0, $workers, 0, 0] : [0, 0, 0, 0, 0]);
})->with(['here' => ['stated', 1], 'in workers' => ['default', 3]])->with([
    'without them first' => [[false, false, true, true, false]],
    'with them first' => [[true, true, false, false, true]],
]);

it('runs the stand-in where the extension it replaces runs', function (): void {
    [$direct, $after] = operationExtensionsBesideStandIns('stated', OperationPhase::Overrides);

    expect($after)->toBe(array_map(
        static fn (string $class): string => $class === AttributeOverridesExtension::class ? BundledOverridesExtension::class : $class,
        $direct,
    ));
});

it('leaves out what the bundle may not publish', function (bool $cached): void {
    $bundle = json_decode(BundledBuild::collect('stated')[0]);
    $either = array_values(array_filter($bundle->operations, static fn (stdClass $each): bool => $each->path === '/api/stated/either' && $each->method === 'GET'));
    $either[0]->facts[] = (object) ['fact' => 'acme.new', 'affects' => 'security'];
    $bundle->operations = array_values(array_filter($bundle->operations, static fn (stdClass $each): bool => $each->path !== '/api/stated/nothing'));
    $read = FactsBundle::read((string) json_encode($bundle));
    if ($cached) {
        fragmentCacheDir('operation-facts');
        BundledBuild::publish($read, 'stated');
    }

    $paths = json_decode(BundledBuild::publish($read, 'stated'), true)['paths'];
    expect(array_keys($paths))->toBe(['/api/stated/docblock', '/api/stated/either', '/api/stated/everything', '/api/stated/filled', '/api/stated/reason'])
        ->and($paths['/api/stated/either'])->toHaveKey('post')
        ->and($paths['/api/stated/either'])->not->toHaveKey('get');
})->with(['built' => [false], 'cached' => [true]]);
