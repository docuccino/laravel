<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\Contracts\RouteFilter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\BuildWorkers;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Tests\Fixtures\BuildFailure\AuthenticatedRoutes;
use Docuccino\Laravel\Tests\Fixtures\BuildFailure\OrphanController;
use Docuccino\Laravel\Tests\Fixtures\BuildFailure\RedisStore;
use Docuccino\Laravel\Tests\Fixtures\BuildFailure\StoredReportController;
use Docuccino\Laravel\Tests\Fixtures\BuildFailure\ThrowingExtension;
use Docuccino\Laravel\Tests\Fixtures\BuildFailure\UnboundController;
use Docuccino\Laravel\Tests\Fixtures\BuildFailure\UnconstructableController;
use Docuccino\Laravel\Tests\Fixtures\BuildFailure\UninstalledController;
use Docuccino\Laravel\Tests\Support\ThrowingTypeEngine;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Http\JsonResponse;
use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Http\Controllers\BrokenController;
use Workbench\App\Http\Controllers\FormController;

afterEach(function (): void {
    removeFragmentCacheDirs('route-build-failure');
    removeFragmentCacheDirs('route-build-failure-workers');
});

it('says what an action that is not there names', function (string|array $action, string $why, string $building): void {
    bindStubEngine();
    app('router')->get('api/zz-absent', $action);

    $failure = buildFailureOf('GET /api/zz-absent');

    expect($failure->message)->toBe('GET /api/zz-absent was left out of the document, because it failed to build: '.$why)
        ->and($failure->help)->toBe('Building '.$building.".\nCorrect the route, or remove it. A class that was just added or moved needs `composer dump-autoload`.");
})->with([
    'a method the controller does not have' => [[BrokenController::class, 'ghost'], BrokenController::class.' has no method ghost()', BrokenController::class.'@ghost'],
    'a controller that does not exist' => [['App\\Http\\Controllers\\GoneController', 'index'], 'its action names App\\Http\\Controllers\\GoneController, and no such class can be loaded', 'App\\Http\\Controllers\\GoneController@index'],
]);

it('never quotes a closure out of the route cache, whose text is its source', function (): void {
    bindStubEngine();
    $route = app('router')->get('api/zz-cached', static fn (): string => 'hunter2');
    $route->prepareForSerialization();

    $failure = buildFailureOf('GET /api/zz-cached');

    expect($route->getAction('uses'))->toContain('hunter2')
        ->and($failure->message)->toEndWith('its action is a closure kept in the route cache, which cannot be read back. Run `php artisan route:clear`, then build again')
        ->and($failure->message.$failure->help)->not->toContain('hunter2')->not->toContain('SerializableClosure');
});

it('says which class is missing where the controller will not load', function (): void {
    bindStubEngine();
    app('router')->get('api/zz-orphan', [OrphanController::class, 'index']);

    $failure = buildFailureOf('GET /api/zz-orphan');

    expect($failure->message)->toEndWith('because it failed to build: Class "Vendor\\Absent\\BaseController" not found')
        ->and($failure->help)->toBe(implode("\n", [
            'Building '.OrphanController::class.'@index.',
            'Raised at tests/Fixtures/BuildFailure/OrphanController.php:10.',
            'Nothing can be loaded under that name. Check how it is spelled where it is used and that its package is installed. A class that was just added or moved needs `composer dump-autoload`; a name the container should know needs a binding.',
        ]));
});

it('keeps an operation that touches a class it cannot load, with what else is known of it', function (string $action, string $body, array $parameters): void {
    $builder = new ClassT(QueryBuilder::class);
    $controller = StoredReportController::class;
    $trace = TraceScript::forBody($body, callTypes: array_fill_keys(['for', 'allowedSorts', 'query'], $builder) + ['store' => new ClassT(RedisStore::class)]);
    app()->instance(TypeEngine::class, WorkbenchEngine::make(
        analysisOverrides: [$controller.'::'.$action => new ActionAnalysis(returns: [new ReturnSite(new ClassT(JsonResponse::class, [new ArrayShapeT([
            new ArrayShapeField('stored', ScalarT::bool()),
        ])]), new SourceLocation(''))])],
        traceOverrides: [$controller.'::'.$action => $trace],
    ));
    app('router')->get('api/zz-stored', [$controller, $action]);

    $result = generateDocument();
    $operation = $result->document->toArray()['paths']['/api/zz-stored']['get'] ?? null;

    expect(array_column(diagnosticsCoded($result->diagnostics, 'route.build-failed'), 'routeSignature'))->not->toContain('GET /api/zz-stored')
        ->and($operation)->toBeArray()
        ->and(array_column($operation['parameters'] ?? [], 'name'))->toBe($parameters)
        ->and($operation['responses'])->toHaveKey('200');
})->with([
    'built' => ['built', '$store = new \\'.RedisStore::class.'; \\'.QueryBuilder::class."::for(\\Workbench\\App\\Models\\Gadget::class)->allowedSorts('name')->paginate();", ['sort', 'page']],
    'held by what the action is handed, and asked of its constructor' => ['held', '$reports->query()->allowedSorts("name")->paginate();', ['sort', 'page']],
    'given back' => ['returned', '$reports->store()->get("daily");', []],
]);

it('leaves out a route whose controller could not be asked for its middleware, in every document of the run', function (): void {
    bindStubEngine();
    app('router')->get('api/zz-tenant', [UnconstructableController::class, 'index']);

    // Laravel notes a route down as having no middleware before it asks, so a second build would find none.
    foreach ([1, 2] as $_) {
        $result = generateDocument();
        $failed = diagnosticsCoded($result->diagnostics, 'route.build-failed');

        expect($result->document->toArray()['paths'])->not->toHaveKey('/api/zz-tenant')->toHaveKey('/api/forms')
            ->and(array_column($failed, 'routeSignature'))->toBe(['GET /api/broken', 'GET /api/zz-tenant'])
            ->and($failed[1]->message)->toEndWith('No tenant is set')
            ->and($failed[1]->help)->toContain('Raised at tests/Fixtures/BuildFailure/UnconstructableController.php:20.');
    }
});

it('asks a route again where the application already swallowed its controller\'s refusal', function (): void {
    bindStubEngine();
    $bound = app('router')->get('api/zz-swallowed', [UnboundController::class, 'index'])->middleware('auth:web');
    $broken = app('router')->get('api/zz-still-broken', [UnconstructableController::class, 'index'])->middleware('auth:web');
    foreach ([$bound, $broken] as $route) {
        rescue(static fn (): array => $route->gatherMiddleware(), report: false);
        // What Laravel now remembers of a route that runs `auth:web`.
        expect($route->gatherMiddleware())->toBe([]);
    }
    app()->bind(RouteFilter::class, AuthenticatedRoutes::class);

    $result = generateDocument();
    $paths = $result->document->toArray()['paths'];

    expect($paths['/api/zz-swallowed']['get']['responses'])->toHaveKey('401')
        ->and($paths)->not->toHaveKey('/api/zz-still-broken')
        ->and(array_column(diagnosticsCoded($result->diagnostics, 'route.build-failed'), 'routeSignature'))->toBe(['GET /api/broken', 'GET /api/zz-still-broken']);
});

it('asks a route that has no middleware for it once, however many documents there are', function (): void {
    bindStubEngine();
    $asked = 0;
    app()->bind(RouteFilter::class, static function () use (&$asked): RouteFilter {
        $asked++;

        return new AuthenticatedRoutes;
    });
    foreach (['one', 'two', 'three'] as $route) {
        app('router')->get('api/zz-'.$route, [UnboundController::class, 'index']);
    }

    foreach ([1, 2, 3] as $_) {
        generateDocument();
    }

    expect($asked)->toBe(3);
});

it('names the extension that threw, the place, and never an argument', function (): void {
    bindStubEngine();
    Docuccino::extend(new ThrowingExtension);
    app('router')->get('api/zz-thrown', [FormController::class, 'index']);
    app('router')->get('api/zz-framework', static fn () => null);

    $thrown = buildFailureOf('GET /api/zz-thrown');
    $framework = buildFailureOf('GET /api/zz-framework');

    expect($thrown->message)->toEndWith('because it failed to build: The rates service refused 7 characters')
        ->and($thrown->help)->toBe(implode("\n", [
            'Building '.FormController::class.'@index, in the extension '.ThrowingExtension::class.'.',
            'Raised at tests/Fixtures/BuildFailure/ThrowingExtension.php:33.',
            'That extension is not part of Docuccino. Fix it if it is yours, or report it to the package it comes from.',
        ]))
        ->and($thrown->message.$thrown->help)->not->toContain('hunter2')
        // Raised by the framework, so the line of theirs that asked for it is the one to open.
        ->and($framework->help)->toMatch('#^Building the closure of this route, in the extension \S+ThrowingExtension\.\nRaised at vendor/laravel/framework/src/Illuminate/Container/Container\.php:\d+, reached from tests/Fixtures/BuildFailure/ThrowingExtension\.php:26\.\n#');
});

it('points at the application\'s own code where that is what threw', function (): void {
    app()->instance(TypeEngine::class, new ThrowingTypeEngine(WorkbenchEngine::make(), FormController::class.'::index'));

    // The stand-in engine is not one of Docuccino's packages, so it reads as the application's.
    expect(buildFailureOf('GET /api/forms')->help)
        ->toMatch('#^Building '.preg_quote(FormController::class).'@index\.\nRaised at tests/Support/ThrowingTypeEngine\.php:\d+\.\nThat is this application\'s code, #');
});

it('owns up to a throw of its own, and says what to report', function (): void {
    $analysis = (new ReflectionClass(ActionAnalysis::class))->newInstance(diagnostics: ['not a diagnostic']);
    app()->instance(TypeEngine::class, new StubTypeEngine([FormController::class.'::index' => $analysis]));

    expect(buildFailureOf('GET /api/forms')->help)
        ->toContain("\nRaised at src/")
        ->toContain('That is Docuccino\'s own code, so this is a bug in Docuccino. Please report it at https://github.com/docuccino/docuccino/issues with this message and its code');
});

it('says the same cold, warm and in workers', function (): void {
    fragmentCacheDir('route-build-failure');
    Docuccino::extend(new ThrowingExtension);
    app('router')->get('api/zz-thrown', [FormController::class, 'index']);
    app('router')->get('api/zz-orphan', [OrphanController::class, 'index']);
    bindStubEngine();

    $said = static fn (): array => array_map(
        static fn (Diagnostic $d): array => $d->toArray(),
        diagnosticsCoded(generateDocument()->diagnostics, 'route.build-failed'),
    );

    $cold = $said();
    expect($cold)->toHaveCount(3)->and($said())->toBe($cold);

    if (BuildWorkers::forkable()) {
        fragmentCacheDir('route-build-failure-workers');
        app()->instance(BuildWorkers::class, new BuildWorkers(static fn (): int => 3));
        expect($said())->toBe($cold);
    }
});

it('sends the reader to the constructor where the container says no and no code of theirs was running', function (): void {
    bindStubEngine();
    app('router')->get('api/zz-unbound', [UnboundController::class, 'index']);

    $failure = buildFailureOf('GET /api/zz-unbound');

    expect($failure->message)->toEndWith('Target ['.RouteFilter::class.'] is not instantiable while building ['.UnboundController::class.'].')
        ->and($failure->help)->toMatch('#^Building \S+UnboundController@index\.\nRaised at vendor/laravel/framework/\S+/Container\.php:\d+\.\nThe cause can\'t be told from here\. If this is a controller, look first at its constructor: #')
        ->not->toContain('github.com');
});

it('says a class the constructor asks for is missing, in the container\'s words or PHP\'s', function (): void {
    bindStubEngine();
    app('router')->get('api/zz-uninstalled', [UninstalledController::class, 'index']);

    $failure = buildFailureOf('GET /api/zz-uninstalled');

    expect($failure->message)->toEndWith('Target class [Vendor\Absent\Rates] does not exist.')
        ->and($failure->help)->toContain("\nNothing can be loaded under that name.");
});

it('sends a syntax error to the line it is on', function (): void {
    bindStubEngine();
    $file = sys_get_temp_dir().'/ZzUnfinishedController.php';
    file_put_contents($file, "<?php\n\nclass ZzUnfinishedController\n{\n    publik function index() {}\n}\n");
    $loader = static function (string $class) use ($file): void {
        if ($class === 'ZzUnfinishedController') {
            require $file;
        }
    };
    spl_autoload_register($loader);
    app('router')->get('api/zz-unfinished', ['ZzUnfinishedController', 'index']);

    try {
        $failure = buildFailureOf('GET /api/zz-unfinished');
    } finally {
        spl_autoload_unregister($loader);
        unlink($file);
    }

    expect($failure->message)->toContain('syntax error')
        ->and($failure->help)->toBe("Building ZzUnfinishedController@index.\nRaised at ZzUnfinishedController.php:5.\nPHP can't read that file. Correct the syntax there.");
});

it('reports a route whatever a filter says of middleware nobody could read', function (string $controller): void {
    bindStubEngine();
    setBuild('documents.default.routes.filter', AuthenticatedRoutes::class);
    app('router')->get('api/zz-filtered', [$controller, 'index']);

    expect(array_column(diagnosticsCoded(generateDocument()->diagnostics, 'route.build-failed'), 'routeSignature'))->toBe(['GET /api/zz-filtered']);
})->with([
    'its constructor throws' => [UnconstructableController::class],
    'it will not load' => [OrphanController::class],
    'it is not there' => ['App\\Http\\Controllers\\GoneController'],
]);

it('says nothing of a route that fails and is not this document\'s', function (): void {
    bindStubEngine();
    setBuild('documents.default.routes.exclude', ['api/zz-private']);
    app('router')->get('api/zz-private', [UnconstructableController::class, 'index']);
    app('router')->get('api/zz-hidden', [UnconstructableController::class, 'hidden']);
    app('router')->get('api/zz-elsewhere', [UnconstructableController::class, 'elsewhere']);

    expect(array_column(diagnosticsCoded(generateDocument()->diagnostics, 'route.build-failed'), 'routeSignature'))->toBe(['GET /api/broken']);
});

it('does not answer for a route that fails now from what was stored when it built', function (): void {
    fragmentCacheDir('route-build-failure');
    bindStubEngine();
    // Registered with what its constructor adds, so nothing but the failure tells the two builds apart.
    $route = app('router')->get('api/zz-tenant', [UnconstructableController::class, 'index'])->middleware('auth:web');

    app()->instance('tenant', true);
    expect(generateDocument()->document->toArray()['paths'])->toHaveKey('/api/zz-tenant');

    app()->forgetInstance('tenant');
    $route->flushController();
    expect(generateDocument()->document->toArray()['paths'])->not->toHaveKey('/api/zz-tenant');
});

it('does not call an exclusion unmatched where the middleware could not be read', function (): void {
    bindStubEngine();
    app('router')->get('api/zz-tenant', [UnconstructableController::class, 'index'])->withoutMiddleware('zz-unaliased');

    expect(diagnosticsCoded(generateDocument()->diagnostics, 'route.unmatched-exclusion'))->toBe([]);
});
