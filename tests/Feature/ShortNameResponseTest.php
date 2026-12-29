<?php

declare(strict_types=1);

use Docuccino\Laravel\Tests\Fixtures\ShortNameResponse\DeclarationsController;
use Docuccino\Laravel\Tests\Fixtures\ShortNameResponse\PanelController;
use Illuminate\Routing\Router;

/**
 * End-to-end proof that a `#[Response(type: '<ShortName>')]` short class name resolves through the
 * controller file's ImportContext into the real body schema — the feature a real Scramble migration
 * leans on, previously covered only at the TypeStringParser unit level. A resolution failure would
 * degrade the 200 body to a bare object with no properties, so asserting PanelData's resolved
 * properties is the signal.
 */
it('resolves a short-name #[Response] type through the controller ImportContext end-to-end', function (): void {
    bindStubEngine();

    /** @var Router $router */
    $router = app('router');
    $router->get('api/panel', [PanelController::class, 'show']);

    $document = generateDocument()->document->toArray();

    $schema = $document['paths']['/api/panel']['get']['responses']['200']['content']['application/json']['schema'];

    // The short name `WidgetData` resolved (through the file's `use` import) to the real
    // Workbench\App\Data\WidgetData class: the body hoists to a #/components/schemas/WidgetData $ref,
    // and that component carries WidgetData's typed properties. A resolution failure would degrade the
    // body to a bare object with neither a $ref nor the hoisted component.
    expect($schema['$ref'] ?? null)->toBe('#/components/schemas/WidgetData');

    $component = $document['components']['schemas']['WidgetData'];
    expect($component['type'])->toBe('object')
        ->and($component['properties'])->toHaveKeys(['id', 'name', 'status']);
});

/**
 * Only the response side reads the controller's imports today. A parameter or a body field is read as written, so its
 * short name is a class nobody can load and it publishes the vague object rather than somebody else's enum.
 */
it('resolves a short name in a response header, and in no parameter or body field', function (): void {
    bindStubEngine();

    /** @var Router $router */
    $router = app('router');
    $router->post('api/panel/{path}', [DeclarationsController::class, 'store']);

    $operation = generateDocument()->document->toArray()['paths']['/api/panel/{path}']['post'];

    $parameters = [];
    foreach ($operation['parameters'] as $parameter) {
        unset($parameter['schema']['x-docuccino']);
        $parameters[$parameter['in']] = $parameter['schema'];
    }

    expect($operation['responses']['200']['headers']['X-Channel']['schema'])->toBe(['$ref' => '#/components/schemas/FormChannel'])
        ->and($parameters)->toBe(['path' => ['type' => 'object'], 'query' => ['type' => 'object'], 'header' => ['type' => 'object'], 'cookie' => ['type' => 'object']])
        ->and($operation['requestBody']['content']['application/json']['schema']['properties']['body'])->toBe(['type' => 'object']);
});

it('resolves a webhook\'s short names through the file that declares it', function (): void {
    app()->setBasePath(dirname(__DIR__, 2));
    bindStubEngine();

    $webhook = generateDocument(static function (array $raw): array {
        $raw['webhooks'] = ['dir' => 'tests/Fixtures/Webhooks/ShortNames'];

        return $raw;
    })->document->toArray()['webhooks']['channel.opened']['post'];

    expect($webhook['requestBody']['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/WidgetData'])
        ->and($webhook['responses']['202']['content']['application/json']['schema']['$ref'] ?? null)->toBe('#/components/schemas/FormChannel');
});
