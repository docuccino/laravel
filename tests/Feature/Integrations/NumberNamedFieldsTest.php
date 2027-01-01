<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Laravel\Integrations\Eloquent\ModelSchema;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\CastMetaResource;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\EnvelopeController;
use Docuccino\Laravel\Tests\Fixtures\Eloquent\YearlyTotal;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;

/*
 * A field may be named by a number, a year say, and the client has to send and read it by that name.
 */

it('keeps the name of a member with() adds', function (): void {
    $shape = static fn (string ...$names): ActionAnalysis => new ActionAnalysis(returns: [
        new ReturnSite(new ArrayShapeT(array_map(static fn (string $name): ArrayShapeField => new ArrayShapeField($name, ScalarT::string()), $names)), new SourceLocation('')),
    ]);
    $result = localityBuild(
        static fn (Router $router) => $router->get('api/zz-years', [EnvelopeController::class, 'cast']),
        static fn (): TypeEngine => WorkbenchEngine::make(analysisOverrides: [
            EnvelopeController::class.'::cast' => new ActionAnalysis(returns: [new ReturnSite(new ClassT(CastMetaResource::class), new SourceLocation(''))]),
            CastMetaResource::class.'::toArray' => $shape('2023'),
            CastMetaResource::class.'::with' => $shape('2024', 'unit'),
        ]),
    );
    $document = $result->document->toArray();
    $body = $document['paths']['/api/zz-years']['get']['responses']['200']['content']['application/json']['schema'];

    expect(array_map(strval(...), array_keys($body['properties'])))->toBe(['data', '2024', 'unit'])
        ->and($body['required'])->toBe(['data', '2024', 'unit'])
        ->and($document['components']['schemas']['CastMetaResource']['required'])->toBe(['2023']);
});

it('publishes a column a model names by a number', function (): void {
    $components = new ComponentRegistry;
    (new SchemaConverter([new ModelSchema, ...DefaultTypeMappers::all()], new StubTypeEngine, $components))->toSchema(new ClassT(YearlyTotal::class));

    expect(array_map(strval(...), array_keys($components->schemas()['YearlyTotal']['properties'])))->toContain('region', '2024');
});
