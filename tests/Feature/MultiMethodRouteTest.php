<?php

declare(strict_types=1);

use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Laravel\Config\DocumentConfigFactory;
use Docuccino\Laravel\Pipeline\DocumentGenerator;
use Docuccino\Laravel\Tests\Fixtures\ResponseLinks\ParcelController;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;
use Workbench\App\Http\Controllers\FormController;

/**
 * A route registered for several verbs documents one operation per method (arch F8): PUT|PATCH
 * yields two operations sharing a path, each with its own operation identity.
 */
beforeEach(function (): void {
    app()->instance(TypeEngine::class, WorkbenchEngine::make());
});

function buildMultiMethod(): array
{
    /** @var array<string, mixed> $raw */
    $raw = documentSettings();
    $config = app(DocumentConfigFactory::class)->make('default', $raw);

    return app(DocumentGenerator::class)->generate($config, app(TypeEngine::class))->document->toArray();
}

it('documents every verb of a match() route as its own operation', function (): void {
    /** @var Router $router */
    $router = app('router');
    $router->match(['put', 'patch'], 'api/forms/{form}/status', [FormController::class, 'show']);

    $paths = buildMultiMethod()['paths'];

    expect($paths['/api/forms/{form}/status'])->toHaveKeys(['put', 'patch']);

    $putId = $paths['/api/forms/{form}/status']['put']['x-docuccino']['id'] ?? null;
    $patchId = $paths['/api/forms/{form}/status']['patch']['x-docuccino']['id'] ?? null;

    // Distinct operations carry distinct identities (identity folds in the method).
    expect($putId)->not->toBeNull()
        ->and($patchId)->not->toBeNull()
        ->and($putId)->not->toBe($patchId);
});

it('gives the PUT and the PATCH of a resource an id each', function (): void {
    $result = localityBuild(static function (Router $router): void {
        $router->apiResource('api/parcels', ParcelController::class)->only('update');
    });

    expect(array_map(static fn (array $operation): string => $operation['operationId'], $result->document->toArray()['paths']['/api/parcels/{parcel}']))
        ->toBe(['put' => 'parcels.update', 'patch' => 'parcels.update.patch'])
        ->and(array_column(array_map(static fn ($diagnostic): array => $diagnostic->toArray(), $result->diagnostics), 'code'))->not->toContain('route.duplicate-operation-id');

    assertGolden('resource-update.uir.json', (new UirEmitter)->emit($result->document));
});

it('names a PATCH after its route, whatever another route takes from it', function (?string $other): void {
    $result = localityBuild(static function (Router $router) use ($other): void {
        $router->match(['PUT', 'PATCH'], 'api/parcels/{parcel}', [ParcelController::class, 'update'])->name('parcels.update');
        $other === null ?: $router->put($other, [ParcelController::class, 'show'])->name('parcels.replace');
    });

    // A client's parcelsUpdate() must not turn from a PUT into a PATCH because a route was added.
    expect($result->document->toArray()['paths']['/api/parcels/{parcel}']['patch']['operationId'])->toBe('parcels.update.patch');
})->with(['alone' => [null], 'its PUT taken' => ['api/parcels/{parcel}'], 'another path' => ['api/crates/{parcel}']]);
