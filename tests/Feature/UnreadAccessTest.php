<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ThrowConfidence;
use Docuccino\Core\Inference\ThrowDisposition;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Laravel\Tests\Fixtures\UnreadAccess\MistypedSecurityBase;
use Docuccino\Laravel\Tests\Fixtures\UnreadAccess\MistypedSecurityChild;
use Docuccino\Laravel\Tests\Fixtures\UnreadAccess\MistypedSecurityController;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Workbench\App\Http\Controllers\FormController;
use Workbench\App\Http\Controllers\WidgetController;

/*
 * An operation with no `security` tells its reader that anybody may call it. Where the build knows that
 * something about who may call it could not be read, it may not say that: what is known is published, and an
 * operation left with nothing to say is not in the document at all.
 */
beforeEach(function (): void {
    $this->configured = static function (): void {
        bindStubEngine();
        setDocuments(['access' => [
            'info' => ['title' => 'Access', 'version' => '1.0.0'],
            'routes' => ['include' => ['api/access/*']],
            'error_responses' => 'default',
            'security' => ['auth_middleware' => 'auth*'],
        ]]);
    };
    ($this->configured)();

    $this->route = static fn (string $path, array $action): Route => app('router')->get('api/access/'.$path, $action);

    /** @return array{0: array<string, mixed>|null, 1: list<Diagnostic>, 2: list<Diagnostic>} the operation, what left it out, and what only warns */
    $this->published = static function (string $path): array {
        $result = generateDocument(key: 'access');

        return [
            $result->document->toArray()['paths']['/api/access/'.$path]['get'] ?? null,
            diagnosticsCoded($result->diagnostics, 'route.build-failed'),
            diagnosticsCoded($result->diagnostics, 'attribute.unreadable'),
        ];
    };
});

it('leaves out an operation whose declared requirement cannot be built', function (array $action, string $declaration): void {
    ($this->route)('mistyped', $action);
    ($this->route)('beside', [FormController::class, 'index']);

    [$operation, $leftOut, $warned] = ($this->published)('mistyped');

    expect($operation)->toBeNull()
        ->and($leftOut)->toHaveCount(1)
        ->and($leftOut[0]->severity->value)->toBe('error')
        ->and($leftOut[0]->routeSignature)->toBe('GET /api/access/mistyped')
        ->and($leftOut[0]->message)->toContain('left out of the document')->toContain($declaration)
        ->and($leftOut[0]->help)->toContain('TypeError')
        // One mistake is one report.
        ->and($warned)->toBe([])
        ->and(($this->published)('beside')[0])->not->toBeNull();
})->with([
    'on the action' => [[MistypedSecurityController::class, 'security'], '#[Security] on '.MistypedSecurityController::class.'::security'],
    'on an action from a trait' => [[MistypedSecurityController::class, 'fromTrait'], '#[Security] on '.MistypedSecurityController::class.'::fromTrait'],
    'on the class' => [[MistypedSecurityBase::class, 'onClass'], '#[Security] on '.MistypedSecurityBase::class],
    'on a parent' => [[MistypedSecurityChild::class, 'onParent'], '#[Security] on '.MistypedSecurityBase::class],
    'the abilities a token needs' => [[MistypedSecurityController::class, 'abilities'], '#[Abilities] on '.MistypedSecurityController::class.'::abilities'],
]);

it('publishes what is known about who may call it, and warns', function (string $method, ?string $middleware, array $security, mixed $published): void {
    foreach ($security as $setting => $value) {
        setBuild('documents.access.security.'.$setting, $value);
    }
    $route = ($this->route)('mistyped', [MistypedSecurityController::class, $method]);
    if ($middleware !== null) {
        $route->middleware($middleware);
    }

    [$operation, $leftOut, $warned] = ($this->published)('mistyped');

    expect($leftOut)->toBe([])
        ->and($warned)->toHaveCount(1)
        ->and($operation)->not->toBeNull()
        ->and($operation['security'] ?? 'absent')->toEqual($published);
})->with([
    'the requirement its middleware has' => ['security', 'auth:web', ['schemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']], 'default' => [['bearer' => []]]], [['bearer' => []]]],
    'the 401 its middleware gives' => ['security', 'auth:web', [], 'absent'],
    'the 403 its gate gives' => ['security', 'can:view', [], 'absent'],
    'another way in that was read' => ['oneOfTwo', null, [], [['apiKey' => []]]],
    'the requirement of the whole document' => ['security', null, ['document' => [['bearer' => []]]], 'absent'],
    'that its author opened it' => ['open', null, [], []],
    'that signing in is optional' => ['optional', null, [], [[]]],
]);

it('keeps an operation whose unreadable abilities the document would not have published', function (): void {
    setBuild('documents.access.integrations.sanctum.enabled', false);
    ($this->route)('mistyped', [MistypedSecurityController::class, 'abilities']);

    [$operation, $leftOut, $warned] = ($this->published)('mistyped');

    expect($operation)->not->toBeNull()->and($leftOut)->toBe([])->and($warned)->toHaveCount(1);
});

it('leaves out an operation whose document says nothing of the guests it refuses', function (): void {
    // With no error responses in the document nothing says that this route refuses a guest.
    setBuild('documents.access.error_responses', 'none');
    ($this->route)('mistyped', [MistypedSecurityController::class, 'security'])->middleware('auth:web');

    [$operation, $leftOut] = ($this->published)('mistyped');

    expect($operation)->toBeNull()->and($leftOut)->toHaveCount(1);
});

it('leaves out an operation whose only 401 is one its action gives', function (string $method, array $throws): void {
    $action = MistypedSecurityController::class.'::'.$method;
    app()->instance(TypeEngine::class, new StubTypeEngine([$action => new ActionAnalysis(throws: $throws)]));
    ($this->route)('mistyped', [MistypedSecurityController::class, $method]);

    [$operation, $leftOut] = ($this->published)('mistyped');

    expect($operation)->toBeNull()->and($leftOut)->toHaveCount(1);
})->with([
    'declared' => ['wrongCode', []],
    'thrown' => ['security', [new ThrownException(HttpException::class, 401, [], ThrowConfidence::Certain, ThrowDisposition::Signal)]],
]);

it('leaves the same routes out of every document where a middleware block throws', function (): void {
    refreshWithoutHttpKernel();
    ($this->configured)();
    setBuild('documents.twin', documentSettings('access'));
    app()->afterResolving(HttpKernel::class, static fn () => throw new RuntimeException('the block threw'));
    ($this->route)('route', [FormController::class, 'index'])->middleware('api');

    foreach (['access', 'twin', 'access'] as $key) {
        $result = generateDocument(key: $key);

        expect($result->document->toArray()['paths'] ?? [])->not->toHaveKey('/api/access/route')
            ->and(diagnosticsCoded($result->diagnostics, 'route.build-failed'))->toHaveCount(1)
            ->and(diagnosticsCoded($result->diagnostics, 'route.middleware-registrations-unreadable'))->toHaveCount(1);
    }
});

it('leaves it out of every document of one export', function (): void {
    refreshWithoutHttpKernel();
    ($this->configured)();
    setBuild('documents.twin', documentSettings('access'));
    app()->afterResolving(HttpKernel::class, static fn () => throw new RuntimeException('the block threw'));
    ($this->route)('route', [FormController::class, 'index'])->middleware('api');
    ($this->route)('beside', [FormController::class, 'index']);
    $files = [];
    foreach (['access', 'twin'] as $key) {
        setBuild('documents.'.$key.'.export.path', $files[] = sys_get_temp_dir().'/docuccino-'.$key.'-'.uniqid().'.json');
    }

    $this->artisan('docuccino:export')->assertSuccessful();

    foreach ($files as $file) {
        expect(file_get_contents($file))->toContain('/api/access/beside')->not->toContain('/api/access/route');
        unlink($file);
    }
});

it('leaves out a route whose middleware only the unread registrations explain', function (array $middleware, ?string $named): void {
    refreshWithoutHttpKernel();
    ($this->configured)();
    app()->bind(HttpKernel::class, static fn () => throw new RuntimeException('the kernel would not build'));
    // A package adds to the application's group before the kernel has written it, so what is there is not all of it.
    app('router')->pushMiddlewareToGroup('partial', SubstituteBindings::class);
    app('router')->aliasMiddleware('known', SubstituteBindings::class);
    ($this->route)('route', [FormController::class, 'index'])->middleware($middleware);

    [$operation, $leftOut] = ($this->published)('route');

    if ($named === null) {
        expect($operation)->not->toBeNull()->and($leftOut)->toBe([]);

        return;
    }

    expect($operation)->toBeNull()
        ->and($leftOut)->toHaveCount(1)
        ->and($leftOut[0]->message)->toContain('could not be read: '.$named.'.')
        ->and($leftOut[0]->help)->toContain('route.middleware-registrations-unreadable')->toContain('#[Unauthenticated]');
})->with([
    'a group' => [['api'], 'api'],
    'an alias, with arguments' => [['members:gold'], 'members'],
    'a group a package added to' => [['partial'], 'partial'],
    'beside middleware that signs nobody in' => [['throttle:api', 'api'], 'api'],
    'beside its own authenticator' => [['api', 'auth:web'], null],
    'beside its own gate' => [['api', 'can:view'], null],
    'an alias the router holds' => [['known'], null],
    'a class' => [[SubstituteBindings::class], null],
    'none' => [[], null],
]);

it('takes the author\'s word for a route whose middleware could not be read', function (): void {
    refreshWithoutHttpKernel();
    ($this->configured)();
    app()->bind(HttpKernel::class, static fn () => throw new RuntimeException('the kernel would not build'));
    ($this->route)('open', [WidgetController::class, 'store'])->middleware('api');

    [$operation, $leftOut] = ($this->published)('open');

    expect($operation['security'] ?? null)->toBe([])->and($leftOut)->toBe([]);
});

it('leaves out and reports on a warm build what it does on a cold one', function (): void {
    fragmentCacheDir('unread-access');
    ($this->route)('mistyped', [MistypedSecurityController::class, 'security']);
    ($this->route)('kept', [MistypedSecurityController::class, 'security'])->middleware('auth:web');

    $said = static fn (GenerationResult $result): array => array_map(static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(), $result->diagnostics);
    $cold = generateDocument(key: 'access');
    $warm = generateDocument(key: 'access');

    expect((new UirEmitter)->emit($warm->document))->toBe((new UirEmitter)->emit($cold->document))
        ->and($said($warm))->toBe($said($cold))
        ->and(diagnosticsCoded($cold->diagnostics, 'route.build-failed'))->toHaveCount(1)
        ->and(diagnosticsCoded($cold->diagnostics, 'attribute.unreadable'))->toHaveCount(1);
});

afterEach(function (): void {
    removeFragmentCacheDirs('unread-access');
});
