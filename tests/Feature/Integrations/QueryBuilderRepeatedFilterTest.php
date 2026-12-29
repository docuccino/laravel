<?php

declare(strict_types=1);

use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\RepeatedFilterController;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;

/** One of the two takes any text, so a list of values would make a request the server answers look wrong. */
it('publishes a filter registered twice as text where the two differ', function (string $action, string $description, string $representation): void {
    app()->instance(TypeEngine::class, WorkbenchEngine::make(traceOverrides: [
        RepeatedFilterController::class.'::'.$action => TraceScript::forMethod(
            (string) (new ReflectionClass(RepeatedFilterController::class))->getFileName(),
            RepeatedFilterController::class,
            $action,
            receiverFqcn: 'Spatie\\QueryBuilder\\QueryBuilder',
        ),
    ]));
    app(Router::class)->get('api/repeated', [RepeatedFilterController::class, $action]);
    setDocuments(['repeated' => [
        'info' => ['title' => 'Repeated', 'version' => '1.0.0'],
        'routes' => ['include' => ['api/repeated']],
        'representation' => ['filters' => $representation],
    ]]);

    $published = paramsByName(json_decode(json_encode(generateDocument(key: 'repeated')->document->toArray()), true)['paths']['/api/repeated']['get']);
    [$filter, $schema] = $representation === 'deepObject'
        ? [$published['filter']['schema']['properties']['state'], array_diff_key($published['filter']['schema']['properties']['state'], ['description' => true])]
        : [$published['filter[state]'], $published['filter[state]']['schema']];

    expect(array_diff_key($schema, ['x-docuccino' => true]))->toBe(['type' => 'string'])
        ->and($filter['description'])->toBe($description)
        ->and($filter)->not->toHaveKey('explode');
})->with([
    'in two branches' => ['branches', 'Filters the result set by `state`.'],
    // The second list is the only one there is.
    'in two calls of one chain' => ['replaced', 'Substring match on `state`.'],
    'in two statements' => ['inTurn', 'Filters the result set by `state`.'],
    'in one list' => ['together', 'Filters the result set by `state`.'],
    'in one list, an enum first' => ['exactFirst', 'Filters the result set by `state`.'],
    'in one list, an enum last' => ['exactLast', 'Filters the result set by `state`.'],
])->with(['bracketed', 'deepObject']);
