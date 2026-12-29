<?php

declare(strict_types=1);

use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Tests\Fixtures\ComponentNames\ClaimController;
use Docuccino\Laravel\Tests\Fixtures\ComponentNames\SsoController;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\LocalityEngine;
use Illuminate\Routing\Router;

/*
 * Every way two schemas come to want one component name, in one build: classes told apart by a namespace,
 * two pinned identities with none, and two shapes whose bytes are equal. Beside them stand two pairs that
 * contest nothing: the request and response shape of one class, and a class that could be read beside one of
 * its name that could not, which claims none.
 */
$routes = static function (Router $router): void {
    $router->post('api/zz-sso-a', [SsoController::class, 'store']);
    $router->get('api/zz-sso-b', [SsoController::class, 'show']);
    $router->post('api/zz-portal', [ClaimController::class, 'store']);
    $router->get('api/zz-portal', [ClaimController::class, 'show']);

    foreach (['apiUser', 'adminUser', 'brokenGizmo', 'workingGizmo', 'billingReceipt', 'supportReceipt'] as $action) {
        $router->get('api/zz-'.$action, [ClaimController::class, $action]);
    }
};

it('emits the contested component names and their report byte-identically', function () use ($routes): void {
    $result = localityBuild($routes, LocalityEngine::factory());

    assertGolden('component-collisions.uir.json', (new UirEmitter)->emit($result->document));
    assertGolden(
        'component-collisions.diagnostics.json',
        json_encode(diagnosticRecords(diagnosticsCoded($result->diagnostics, 'components.name-collision')), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
    );
});

it('publishes the same from a bundle', function () use ($routes): void {
    BundledBuild::expectGolden('component-collisions.uir.json', static fn (): GenerationResult => localityBuild($routes, LocalityEngine::factory()));
});
