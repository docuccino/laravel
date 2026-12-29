<?php

declare(strict_types=1);

use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\NumericNamesController;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;

/** One route is enough: a name that failed to be a string failed all of it. */
it('publishes names that are all digits as they are sent', function (string $representation, array $settings, array $parameters, array $members): void {
    config()->set('query-builder', $settings);
    app()->instance(TypeEngine::class, WorkbenchEngine::make(traceOverrides: [
        NumericNamesController::class.'::index' => TraceScript::forMethod(
            (string) (new ReflectionClass(NumericNamesController::class))->getFileName(),
            NumericNamesController::class,
            'index',
            receiverFqcn: 'Spatie\\QueryBuilder\\QueryBuilder',
        ),
    ]));
    app(Router::class)->get('api/digits', [NumericNamesController::class, 'index']);
    setDocuments(['digits' => [
        'info' => ['title' => 'Digits', 'version' => '1.0.0'],
        'routes' => ['include' => ['api/digits']],
        'representation' => ['filters' => $representation],
    ]]);

    $result = generateDocument(key: 'digits');
    $codes = array_column(diagnosticRecords($result->diagnostics), 'code');
    // A route that fails is published without its parameters.
    expect($codes)->not->toContain('route.build-failed');

    $emitted = (new UirEmitter)->emit($result->document);
    $document = json_decode($emitted, true);
    $published = paramsByName($document['paths']['/api/digits']['get']);

    expect($codes)->toContain('query-builder.untyped-filter', 'query-builder.enum-name-collision')
        ->and(array_keys($published))->toEqualCanonicalizing($parameters)
        // Members 0 and 1 alone would be a list to PHP.
        ->and($emitted)->not->toMatch('/"properties": \[/');
    foreach ($members as $parameter => $names) {
        expect(array_map(strval(...), array_keys($published[$parameter]['schema']['properties'])))->toEqualCanonicalizing($names);
    }
})->with([
    'a parameter each' => ['bracketed', [], ['filter[0]', 'filter[1]', 'sort', 'include', 'fields', 'fields[0]', 'fields[1]', 'page'], []],
    'one object' => ['deepObject', [], ['filter', 'sort', 'include', 'fields', 'page'], ['filter' => ['0', '1'], 'fields' => ['0', '1', '_']]],
    'one object of digits, beside such suffixes' => ['deepObject', ['parameters' => ['filter' => '0'], 'suffixes' => ['count' => '7', 'exists' => '8']], ['0', 'sort', 'include', 'fields', 'page'], ['0' => ['0', '1', '2'], 'fields' => ['0', '1', '_']]],
]);
