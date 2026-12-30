<?php

declare(strict_types=1);

use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Laravel\Tests\Fixtures\BodyParameterPrecedence\OrderController;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;

/*
 * The attributes reference: put one on the controller to cover every action in it, and the same attribute
 * on an action is more specific and wins. It wins what it states, so what it leaves out is still the class's.
 */

/** @return array{required: bool, schema: array<string, mixed>} */
$bodyOf = static function (string $action): array {
    app('router')->post('api/orders/'.$action, [OrderController::class, $action]);
    app()->instance(TypeEngine::class, WorkbenchEngine::make());

    $body = generateDocument()->document->toArray()['paths']['/api/orders/'.$action]['post']['requestBody'];

    return ['required' => $body['required'] ?? false, 'schema' => $body['content']['application/json']['schema']];
};

it('publishes what an action says of a body field over what its class says', function () use ($bodyOf): void {
    ['required' => $required, 'schema' => $schema] = $bodyOf('store');

    expect($schema['properties']['source'])->toBe(['type' => 'string', 'description' => 'Of the action.'])
        ->and($schema['properties']['meta']['properties']['channel'])->toEqual(['type' => 'string', 'format' => 'uuid', 'description' => 'Of the action.'])
        ->and($schema['properties']['locale'])->toBe(['type' => 'string', 'description' => 'Of the base.'])
        ->and($schema)->not->toHaveKey('required')
        ->and($schema['properties']['meta'])->not->toHaveKey('required')
        // Every field that made the body required is one the action takes that back for.
        ->and($required)->toBeFalse();
});

it('publishes what a class says over what its parent says', function () use ($bodyOf): void {
    ['required' => $required, 'schema' => $schema] = $bodyOf('index');

    expect($schema['properties']['source'])->toBe(['type' => 'integer', 'description' => 'Of the class.'])
        ->and($schema['required'])->toEqualCanonicalizing(['source', 'locale'])
        ->and($required)->toBeTrue();
});

it('publishes what an action of a trait says over the class using it', function () use ($bodyOf): void {
    ['schema' => $schema] = $bodyOf('archive');

    expect($schema['properties']['source'])->toBe(['type' => 'boolean', 'description' => 'Of the trait.'])
        // The trait says nothing about it, so the class still does.
        ->and($schema['required'])->toContain('source');
});
