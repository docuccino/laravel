<?php

declare(strict_types=1);

use Docuccino\Laravel\Tests\Fixtures\DeclaredAccess\OpenController;
use Docuccino\Laravel\Tests\Fixtures\DeclaredAccess\OptionalController;
use Docuccino\Laravel\Tests\Fixtures\DeclaredAccess\SecuredChildController;

/*
 * The declaration nearest the action says who may call it, and an action its author protected never reads as
 * open because the class around it is. Every reader of a declaration has to agree, so each case is asked of all
 * of them at once: the requirement, the 401, the abilities and the permissions.
 */
it('lets the nearest declaration say who may call an operation', function (string $controller, string $method, array $security, bool $refuses, array $abilities): void {
    bindStubEngine();
    app('router')->get('api/declared', [$controller, $method])->middleware(['auth:sanctum', 'abilities:read', 'permission:edit']);

    $operation = generateDocument()->document->toArray()['paths']['/api/declared']['get'];

    expect($operation['security'])->toEqual($security)
        ->and(isset($operation['responses']['401']))->toBe($refuses)
        ->and(array_merge(...array_column($operation['x-abilities'] ?? [], 'abilities')))->toBe($abilities)
        ->and(isset($operation['x-permissions']))->toBe($refuses);
})->with([
    'open class' => [OpenController::class, 'plain', [], false, []],
    'open class, secured action' => [OpenController::class, 'secured', [['key' => []]], true, ['read']],
    'open class, secured action of a trait' => [OpenController::class, 'fromTrait', [['key' => []]], true, ['read']],
    'open class, optional action' => [OpenController::class, 'optional', [[], ['sanctumToken' => []]], true, ['read']],
    'open class, action needing an ability' => [OpenController::class, 'able', [['sanctumToken' => []]], true, ['read', 'publish']],
    'an action that says both' => [OpenController::class, 'both', [], false, []],
    'secured class, open parent' => [SecuredChildController::class, 'plain', [['child' => []]], true, ['read']],
    'secured class, secured action' => [SecuredChildController::class, 'secured', [['key' => []]], true, ['read']],
    'secured class, open action' => [SecuredChildController::class, 'opened', [], false, []],
    'secured class, optional action' => [SecuredChildController::class, 'relaxed', [[], ['child' => []]], true, ['read']],
    'optional class' => [OptionalController::class, 'plain', [[], ['sanctumToken' => []]], true, ['read']],
    'optional class, secured action' => [OptionalController::class, 'secured', [['key' => []]], true, ['read']],
    'optional class, action needing an ability' => [OptionalController::class, 'able', [['sanctumToken' => []]], true, ['read', 'publish']],
    'optional class, open action' => [OptionalController::class, 'opened', [], false, []],
]);

it('asks Passport and the configured default for an action its open class does not decide', function (): void {
    config()->set('auth.guards.partner', ['driver' => 'passport']);
    bindStubEngine();
    app('router')->get('api/declared', [OpenController::class, 'able'])->middleware('auth:partner');
    $security = static fn (): array => generateDocument()->document->toArray()['paths']['/api/declared']['get']['security'];

    expect($security())->toBe([['passport' => []]]);

    setBuild('documents.default.security.schemes', ['bearer' => ['type' => 'http', 'scheme' => 'bearer']]);
    setBuild('documents.default.security.default', [['bearer' => []]]);
    expect($security())->toBe([['bearer' => []]]);
});

it('leaves out an action whose own declaration cannot be read, whatever its class says', function (string $controller): void {
    bindStubEngine();
    app('router')->get('api/declared', [$controller, 'mistyped']);

    $result = generateDocument();

    expect($result->document->toArray()['paths'])->not->toHaveKey('/api/declared')
        ->and(array_column(diagnosticsCoded($result->diagnostics, 'route.build-failed'), 'routeSignature'))->toContain('GET /api/declared');
})->with(['an open class' => OpenController::class, 'a secured class' => SecuredChildController::class]);
