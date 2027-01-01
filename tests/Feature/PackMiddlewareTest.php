<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\ThrowConfidence;
use Docuccino\Core\Inference\ThrowDisposition;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;
use Docuccino\Laravel\Config\DocumentConfigFactory;
use Docuccino\Laravel\Packs\PackFiles;
use Docuccino\Laravel\Packs\PackLoader;
use Docuccino\Laravel\Pipeline\DocumentBuilder;
use Docuccino\Laravel\Support\RouteAuthentication;
use Docuccino\Laravel\Tests\Fixtures\Packs\AccountClosed;
use Docuccino\Laravel\Tests\Fixtures\Packs\AccountMissing;
use Docuccino\Laravel\Tests\Fixtures\Packs\AccountUnpaid;
use Docuccino\Laravel\Tests\Fixtures\Packs\EnsureOwnAbility;
use Docuccino\Laravel\Tests\Fixtures\Packs\EnsureRole;
use Docuccino\Laravel\Tests\Fixtures\Packs\EnsureStaffRole;
use Docuccino\Laravel\Tests\Fixtures\Packs\QuotaExceeded;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

/*
 * Packs about middleware, from the file to the document. The project has no package to thank for any of it:
 * every integration that knows a middleware is off, unless a test turns one on.
 */
beforeEach(function (): void {
    $this->project = (string) realpath(temporaryDirectory('pack-middleware'));
    app()->bind(PackFiles::class, fn (): PackFiles => new PackFiles($this->project, null));
    app()->bind(PackLoader::class, fn (): PackLoader => new PackLoader(app(PackFiles::class), static fn (): ?string => null, static fn (): RouteAuthentication => app(RouteAuthentication::class)));
    foreach (['permission', 'sanctum', 'passport'] as $integration) {
        setBuild('documents.default.integrations.'.$integration.'.enabled', false);
    }
    setBuild('documents.default.error_responses', 'default');
    app(Router::class)->setRoutes(new RouteCollection);
    app(Router::class)->aliasMiddleware('role', EnsureRole::class);

    $this->build = function (array $packs, array $middleware, array $analyses = [], ?DocumentBuilder $builder = null): array {
        foreach ($packs as $name => $body) {
            file_put_contents($this->project.'/'.$name.'.yaml', "pack: 1\nname: {$name}\n".$body);
        }
        setBuild('packs', array_map(static fn (string $name): string => $name.'.yaml', array_keys($packs)));
        app(Router::class)->get('api/packed', static fn () => response()->json(['ok' => true]))->middleware($middleware);
        app()->instance(TypeEngine::class, new StubTypeEngine(analyses: $analyses, callables: $analyses));
        $result = ($builder ?? app(DocumentBuilder::class))->build('default', app(TypeEngine::class));
        $this->document = $result->document->toArray();
        $this->reports = [];
        foreach ($result->diagnostics as $diagnostic) {
            $this->reports[$diagnostic->code][] = $diagnostic->message;
        }

        // Whatever a pack says, what is published has to be a document.
        expect($this->reports)->not->toHaveKey('document.schema-invalid');
        $operation = $result->document->toArray()['paths']['/api/packed']['get'];

        // The action answers nothing the stub engine reads, so every status here is a middleware's.
        return [...$operation, 'responses' => $operation['responses'] ?? []];
    };
    $this->role = static fn (string $class = EnsureRole::class, string $more = 'guest: 401, denied: 403'): string => "middleware:\n  {$class}: { requires: { grant: role, match: any, values: \$args }, {$more} }\n";
});

afterEach(fn () => removeTemporaryDirectory($this->project));

it("documents an application's own role check, by its alias, its class and a class of its own beneath it", function (string $middleware): void {
    app(Router::class)->aliasMiddleware('staff', EnsureStaffRole::class);
    $operation = ($this->build)(['own' => ($this->role)()], [$middleware.':admin,editor']);

    expect($operation['x-permissions'])->toBe([['type' => 'role', 'values' => ['admin', 'editor']]])
        ->and($operation['description'])->toBe('Requires any of these roles: admin, editor')
        ->and(array_map(strval(...), array_keys($operation['responses'])))->toBe(['401', '403'])
        ->and($operation['responses']['403']['description'])->toBe('Forbidden')
        ->and(array_intersect(array_keys($this->reports), ['pack.invalid', 'pack.class-missing', 'route.middleware-unknown']))->toBe([]);
})->with(['role', EnsureRole::class, 'staff']);

it('sends what a pack asks for in the facts bundle', function (): void {
    ($this->build)(['own' => ($this->role)()], ['role:admin,editor']);
    $packs = app(PackLoader::class)->load(['own.yaml']);
    $result = BundledBuild::generate(app(DocumentConfigFactory::class)->make('default', documentSettings('default')), extensions: $packs->extensions);

    expect($result->document->toArray()['paths']['/api/packed']['get']['x-permissions'])->toBe([['type' => 'role', 'values' => ['admin', 'editor']]]);
    BundledBuild::holdLast();
});

it('says nothing about it without a pack', function (): void {
    $operation = ($this->build)([], ['role:admin']);

    expect($operation)->not->toHaveKeys(['x-permissions', 'description'])
        ->and(array_map(strval(...), array_keys($operation['responses'])))->toBe([]);
});

it('leaves the answers alone where a pack says only what it requires', function (): void {
    $operation = ($this->build)(['own' => "middleware:\n  ".EnsureRole::class.": { requires: { grant: role, match: any, values: \$args } }\n"], ['auth', 'role:admin']);

    expect($operation['x-permissions'])->toHaveCount(1)
        ->and(array_map(strval(...), array_keys($operation['responses'])))->toBe(['401']);
});

it('answers with the status a pack gives', function (string $denied, string $more, string $status, string $middleware): void {
    app(Router::class)->aliasMiddleware('password', RequirePassword::class);
    $operation = ($this->build)(['own' => ($this->role)(more: 'denied: '.$denied).$more], [$middleware, 'auth', 'can:view']);

    // Beside the 403 of the gate, not in its place.
    expect(array_map(strval(...), array_keys($operation['responses'])))->toEqualCanonicalizing(['401', '403', $status]);
})->with([
    'a status' => ['404', '', '404', 'role:admin'],
    'an exception the framework knows' => ['Symfony\Component\HttpKernel\Exception\GoneHttpException', '', '410', 'role:admin'],
    'an exception with no status, which is sent as a 500' => [AccountMissing::class, '', '500', 'role:admin'],
    'an exception a pack describes' => ['\\'.QuotaExceeded::class, 'errors: { '.QuotaExceeded::class.": { status: 429 } }\n", '429', 'role:admin'],
]);

it('asks for what a pack states itself, whatever the arguments', function (): void {
    $operation = ($this->build)(['own' => "middleware:\n  ".EnsureRole::class.": { requires: { grant: role, match: any, values: [admin] }, denied: 403 }\n"], ['role']);

    expect($operation['x-permissions'])->toBe([['type' => 'role', 'values' => ['admin']]])->and($operation['responses'])->toHaveKey('403');
});

it('keeps every requirement of a route behind the middleware of several packs and an integration', function (): void {
    setBuild('documents.default.integrations.permission.enabled', true);
    app(Router::class)->aliasMiddleware('password', RequirePassword::class);
    $operation = ($this->build)(['one' => ($this->role)(), 'two' => ($this->role)(RequirePassword::class)], ['password:b', 'permission:edit', EnsureRole::class.':a']);

    // The integration's own first, then the packs' in the order the route runs them.
    expect($operation['x-permissions'])->toBe([
        ['type' => 'permission', 'values' => ['edit']],
        ['type' => 'role', 'values' => ['b']],
        ['type' => 'role', 'values' => ['a']],
    ])->and($operation['description'])->toBe("Requires permission: edit\n\nRequires role: b\n\nRequires role: a");
});

it('publishes the same whatever order the packs are listed in', function (): void {
    app(Router::class)->aliasMiddleware('password', RequirePassword::class);
    $packs = ['one' => ($this->role)(), 'two' => ($this->role)(RequirePassword::class)];

    expect(($this->build)(array_reverse($packs), ['password:b', 'role:a']))->toBe(($this->build)($packs, ['password:b', 'role:a']));
});

it('says a sentence once, whoever says it', function (): void {
    setBuild('documents.default.integrations.permission.enabled', true);
    app(Router::class)->aliasMiddleware('password', RequirePassword::class);
    $spatie = 'middleware: { '.RoleMiddleware::class.": { requires: { grant: role, match: any, values: \$args }, denied: 403 } }\n";
    $operation = ($this->build)(['one' => $spatie, 'two' => ($this->role)().'  '.RequirePassword::class.": { requires: { grant: role, match: any, values: \$args } }\n"], [RoleMiddleware::class.':a', 'role:a', 'password:a']);

    expect($operation['description'])->toBe('Requires role: a')
        ->and($operation['x-permissions'])->toBe([['type' => 'role', 'values' => ['a']]]);
});

it('lets the nearest entry answer alone', function (string $parent, string $child, ?array $permissions, array $statuses): void {
    app(Router::class)->aliasMiddleware('staff', EnsureStaffRole::class);
    $entries = "middleware:\n  ".EnsureRole::class.": { {$parent} }\n";
    // In one pack or in two, the nearer class speaks for the route.
    $both = [
        ['own' => $entries.'  '.EnsureStaffRole::class.": { {$child} }\n"],
        ['own' => $entries, 'staff' => "middleware:\n  ".EnsureStaffRole::class.": { {$child} }\n"],
    ];
    foreach ($both as $packs) {
        $operation = ($this->build)($packs, ['staff:admin']);
        expect($operation['x-permissions'] ?? null)->toBe($permissions)
            ->and(array_map(strval(...), array_keys($operation['responses'])))->toBe($statuses);
    }
})->with([
    'another answer' => ['requires: { grant: role, match: any, values: $args }, guest: 401, denied: 403', 'denied: 404', null, ['404']],
    'a requirement only' => ['guest: 401, denied: 403', 'requires: { grant: permission, match: any, values: $args }', [['type' => 'permission', 'values' => ['admin']]], []],
]);

it("lets a pack's entry for a subclass of a package's middleware answer alone", function (): void {
    setBuild('documents.default.integrations.sanctum.enabled', true);
    app(Router::class)->aliasMiddleware('own', EnsureOwnAbility::class);
    $operation = ($this->build)(['own' => ($this->role)(EnsureOwnAbility::class, 'denied: 404')], ['own:read']);

    expect($operation)->not->toHaveKey('x-abilities')
        ->and($operation['x-permissions'])->toBe([['type' => 'role', 'values' => ['read']]])
        ->and(array_map(strval(...), array_keys($operation['responses'])))->toBe(['404']);
});

/** The status is where the middleware throws the exception, and the engine reads that as it reads an action's throw. */
it('answers with the status the code gives the exception', function (string $denied, array $analyses, string $status): void {
    $operation = ($this->build)(['own' => ($this->role)(more: 'denied: '.$denied)], ['role:admin'], $analyses);

    expect(array_map(strval(...), array_keys($operation['responses'])))->toBe([$status])
        ->and($this->reports)->not->toHaveKey('pack.status-unknown');
})->with([
    'fixed by its class' => [AccountClosed::class, [EnsureRole::class.'::handle' => new ActionAnalysis(throws: [new ThrownException(AccountClosed::class, 410, [], ThrowConfidence::Certain, ThrowDisposition::Signal)])], '410'],
    'given by its own render()' => [AccountUnpaid::class, [AccountUnpaid::class.'::render' => new ActionAnalysis(returns: [new ReturnSite(new ClassT('Illuminate\\Http\\JsonResponse', [ScalarT::string(), new LiteralT(409)]), new SourceLocation(''))])], '409'],
]);

it('has the statuses the real engine reads in a middleware', function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze('app/Http/Middleware/EnsurePortalOpen.php', 'App\\Http\\Middleware\\EnsurePortalOpen', 'handle'));
    $statuses = [];
    foreach ($analysis->throws as $throw) {
        $statuses[class_basename($throw->exceptionFqcn)][] = $throw->httpStatusHint;
    }

    expect($statuses['PortalUnavailableException'])->toBe([503])
        ->and($statuses['LedgerOfflineException'])->toHaveCount(1)
        ->and($statuses['ExportLockedException'])->toEqualCanonicalizing([423, 409]);
})->group('fixture');

it('answers with what the real engine reads in the render() of the exception', function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
    $render = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable('../../../php/laravel/tests/Fixtures/Packs/AccountUnpaid.php', AccountUnpaid::class, 'render'));
    $operation = ($this->build)(['own' => ($this->role)(more: 'denied: '.AccountUnpaid::class)], ['role:admin'], [AccountUnpaid::class.'::render' => $render]);

    expect(array_map(strval(...), array_keys($operation['responses'])))->toBe(['409']);
})->group('fixture');

it('documents no response of a status it can only guess', function (string $denied, array $analyses): void {
    $operation = ($this->build)(['own' => ($this->role)(more: 'denied: '.$denied)], ['role:admin'], $analyses);

    expect($operation['responses'])->toBe([])
        ->and($operation['x-permissions'])->toHaveCount(1)
        ->and($this->reports['pack.status-unknown'])->toHaveCount(1)
        ->and($this->reports['pack.status-unknown'][0])->toContain($denied);
})->with([
    'nothing read the class' => [AccountClosed::class, []],
    'the middleware throws it with several' => [AccountClosed::class, [EnsureRole::class.'::handle' => new ActionAnalysis(throws: array_map(
        static fn (int $status): ThrownException => new ThrownException(AccountClosed::class, $status, [], ThrowConfidence::Certain, ThrowDisposition::Signal),
        [403, 410],
    ))]],
    'nothing of its render() was read' => [AccountUnpaid::class, []],
    'its render() could not be read' => [AccountUnpaid::class, [AccountUnpaid::class.'::render' => new ActionAnalysis(returns: [new ReturnSite(new UnknownT('x'), new SourceLocation(''))])]],
]);

it('reports an exception of no known status once, however many routes and callers it answers', function (): void {
    foreach (['a', 'b'] as $path) {
        app(Router::class)->get('api/'.$path, static fn () => response()->json([]))->middleware('role:'.$path);
    }
    ($this->build)(['own' => ($this->role)(more: 'guest: '.AccountClosed::class.', denied: '.AccountClosed::class)], ['role:admin']);

    expect($this->reports['pack.status-unknown'])->toHaveCount(1)
        ->and(json_encode($this->reports['pack.status-unknown']))->toContain('EnsureRole (pack \"own\")');
});

it("lets the application's own pack describe a middleware of the framework or of a package Docuccino knows", function (): void {
    setBuild('documents.default.integrations.permission.enabled', true);
    $operation = ($this->build)(['own' => "middleware:\n  ".Authenticate::class.": { denied: 404 }\n  ".RoleMiddleware::class.": { denied: 410 }\n"], ['auth', RoleMiddleware::class.':a']);

    expect($operation)->not->toHaveKey('x-permissions')
        ->and(array_map(strval(...), array_keys($operation['responses'])))->toBe(['404', '410']);
});

it('says of an entry that states no requirement only that a middleware refused', function (): void {
    ($this->build)(['own' => "middleware:\n  ".EnsureRole::class.": { denied: 404 }\n"], ['role:a']);

    expect(json_encode($this->document))->toContain('implicit:middleware')->not->toContain('token-middleware');
});

/** A long-running process may keep a builder while the container forgets what one request had. */
it('hears the packs in a builder kept across requests', function (): void {
    $builder = app(DocumentBuilder::class);
    $pack = ['own' => ($this->role)()];
    $first = ($this->build)($pack, ['role:a'], builder: $builder);
    app()->forgetScopedInstances();

    expect($first['responses'])->toHaveKeys(['401', '403'])
        ->and(($this->build)($pack, ['role:a'], builder: $builder))->toBe($first);
    app()->forgetScopedInstances();
    // And forgets them where they are no longer listed.
    expect(($this->build)([], ['role:a'], builder: $builder))->not->toHaveKey('x-permissions');
});

it('says the same in each of two documents of one process', function (): void {
    $documents = [];
    foreach (['first', 'second'] as $key) {
        $documents[$key] = ['info' => ['title' => $key, 'version' => '1'], 'routes' => ['include' => ['api/*']], 'error_responses' => 'default', 'integrations' => ['permission' => ['enabled' => $key === 'second']]];
    }
    setDocuments($documents);
    file_put_contents($this->project.'/own.yaml', "pack: 1\nname: own\n".($this->role)());
    setBuild('packs', ['own.yaml']);
    app(Router::class)->get('api/packed', static fn () => response()->json([]))->middleware(['role:a', RoleMiddleware::class.':b']);
    app()->instance(TypeEngine::class, new StubTypeEngine);
    $builder = app(DocumentBuilder::class);
    $asked = static fn (string $key): array => array_column($builder->build($key, app(TypeEngine::class))->document->toArray()['paths']['/api/packed']['get']['x-permissions'], 'values');

    expect([$asked('first'), $asked('second'), $asked('first')])->toBe([[['a']], [['b'], ['a']], [['a']]]);
});

it('uses neither of two packs that describe one middleware', function (): void {
    $operation = ($this->build)(['one' => ($this->role)(), 'two' => ($this->role)(strtolower(EnsureRole::class))], ['role:a']);

    expect($operation)->not->toHaveKey('x-permissions')->and($this->reports)->toHaveKey('pack.contested');
});

/** PHP finds a class in any case where the file system does, so the declaration answers, on every machine alike. */
it('reports a class that is not there, or is declared in another case, and uses none of the entry', function (Closure $pack, string $names): void {
    class_exists(EnsureRole::class) && class_exists(QuotaExceeded::class);
    $operation = ($this->build)(['own' => $pack($this->role)], ['role:a']);

    expect($operation)->not->toHaveKey('x-permissions')
        ->and($operation['responses'])->not->toHaveKey('403')
        ->and($this->reports['pack.class-missing'] ?? [])->toHaveCount(1)
        ->and($this->reports['pack.class-missing'][0])->toContain($names);
})->with([
    'the middleware, not there' => [static fn (Closure $role): string => $role('App\Nothing'), 'App\Nothing'],
    'the middleware, in another case' => [static fn (Closure $role): string => $role(strtolower(EnsureRole::class)), strtolower(EnsureRole::class)],
    'its alias' => [static fn (Closure $role): string => $role('role'), 'role'],
    'its error, not there' => [static fn (Closure $role): string => $role(more: 'denied: App\Gone'), 'no class is called App\Gone'],
    'its error, in another case' => [static fn (Closure $role): string => $role(more: 'denied: '.strtolower(QuotaExceeded::class)), strtolower(QuotaExceeded::class)],
    'its guest error, not there' => [static fn (Closure $role): string => $role(more: 'guest: App\Gone, denied: 403'), 'no class is called App\Gone'],
]);

it('reports an error that is no exception', function (): void {
    ($this->build)(['own' => ($this->role)(more: 'denied: '.EnsureRole::class)], ['role:a']);

    expect($this->reports['pack.entry-unapplied'][0] ?? '')->toContain('it is no exception');
});

it('reports a middleware name the application does not have, once for each name', function (): void {
    foreach (['b', 'a'] as $path) {
        app(Router::class)->get('api/'.$path, static fn () => response()->json([]))->middleware(['rolle:admin', 'auth', EnsureRole::class.':x']);
    }
    ($this->build)([], ['role:a']);

    expect($this->reports['route.middleware-unknown'])->toBe(['The middleware "rolle" is no alias, group or class the application has, so nothing it asks of a caller is documented. 1 other route names it too.']);
});

it('builds the document where a middleware is a class PHP cannot load', function (): void {
    $broken = static function (string $class): void {
        if ($class === 'App\\Http\\Middleware\\ZzBroken') {
            throw new Error('ZzBroken extends a class that is not installed.');
        }
    };
    spl_autoload_register($broken, prepend: true);

    try {
        app(Router::class)->get('api/broken', static fn () => response()->json([]))->middleware('App\\Http\\Middleware\\ZzBroken');
        $operation = ($this->build)([], ['role:a']);
    } finally {
        spl_autoload_unregister($broken);
    }

    // It is there, so nobody is told to look for a misspelt name.
    expect($operation)->toHaveKey('operationId')
        ->and($this->reports)->not->toHaveKey('route.middleware-unknown');
});

/** An application may give the package's middleware another name, and the requirement it enforces is the same. */
it("documents spatie's middleware under an alias of the application's", function (): void {
    setBuild('documents.default.integrations.permission.enabled', true);
    app(Router::class)->aliasMiddleware('can-do', PermissionMiddleware::class);
    app(Router::class)->aliasMiddleware('permission', EnsureRole::class);

    expect(($this->build)([], ['can-do:edit,web'])['x-permissions'])->toBe([['type' => 'permission', 'values' => ['edit'], 'guard' => 'web']]);
});

it('does not take a middleware of the application for the package\'s because of its alias', function (): void {
    setBuild('documents.default.integrations.permission.enabled', true);

    expect(($this->build)([], ['role:admin']))->not->toHaveKey('x-permissions');
});
