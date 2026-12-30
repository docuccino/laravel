<?php

declare(strict_types=1);

use Docuccino\Attributes\CookieParameter;
use Docuccino\Attributes\HeaderParameter;
use Docuccino\Attributes\PathParameter;
use Docuccino\Attributes\QueryParameter;
use Docuccino\Attributes\Response;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Patch\Contribution;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Router;

/**
 * One thing declared on a controller and again, differently, on its action: the action's is the type that is
 * published, whole, and what the class says of another type is not mixed into it. What it says beside the type
 * still stands where the action is silent.
 */
#[QueryParameter('shape', type: 'array{a: int}', description: 'From the class.')]
#[QueryParameter('scalar', type: 'string', format: 'email', default: 'a@example.com', example: 'b@example.com')]
#[QueryParameter('listed', type: "'open'|'closed'")]
#[QueryParameter('named', type: 'array{a: int}')]
#[QueryParameter('silent', type: 'array{a: int}')]
#[QueryParameter('letters', type: '"a"|"b"', format: 'uuid')]
#[QueryParameter('number', type: 'int', default: 3, example: 5)]
#[HeaderParameter('X-Trace', type: '"a"|"b"', format: 'uuid')]
#[QueryParameter('bounded', type: 'string', format: 'email', example: 'b@example.com')]
#[QueryParameter('filter[status]', type: 'list<string>')]
#[HeaderParameter('X-Shape', type: 'array{a: int}')]
#[CookieParameter('shape', type: 'array{a: int}')]
#[PathParameter('id', type: 'array{a: int}')]
#[Response(200, type: 'array{a: int}', description: 'From the class.')]
#[Response(202, type: 'array{a: int}')]
#[Response(203, type: 'array{a: int}')]
final class ClassAndActionTypeController
{
    #[QueryParameter('shape', type: 'string')]
    #[QueryParameter('scalar', type: 'int')]
    #[QueryParameter('listed', type: 'int')]
    #[QueryParameter('named', type: 'array{b: string}')]
    #[QueryParameter('letters', type: '"a"|"b"')]
    #[QueryParameter('number', type: '"a"|"b"')]
    #[HeaderParameter('X-Trace', type: 'int')]
    #[QueryParameter('silent', description: 'From the action.')]
    #[QueryParameter('bounded', type: 'string')]
    #[QueryParameter('filter[status]', type: 'string')]
    #[HeaderParameter('X-Shape', type: 'string')]
    #[CookieParameter('shape', type: 'string')]
    #[PathParameter('id', type: 'string')]
    #[Response(200, type: 'string')]
    #[Response(202, type: 'list<string>')]
    #[Response(203, description: 'From the action.')]
    public function show(): JsonResponse
    {
        return new JsonResponse;
    }
}

beforeEach(function (): void {
    /** @var Router $router */
    $router = app('router');
    $router->get('api/class-and-action/{id}', [ClassAndActionTypeController::class, 'show']);

    $this->operation = stubDocumentArray()['paths']['/api/class-and-action/{id}']['get'];
    $this->parameter = function (string $in, string $name): array {
        $found = array_values(array_filter($this->operation['parameters'], static fn (array $parameter): bool => [$parameter['in'], $parameter['name']] === [$in, $name]));
        unset($found[0]['schema']['x-docuccino']);

        return $found[0];
    };
});

it('publishes the type an action states and nothing of its class\'s other type', function (string $in, string $name, array $schema): void {
    expect(($this->parameter)($in, $name)['schema'])->toBe($schema);
})->with([
    'a string over an object' => ['query', 'shape', ['type' => 'string']],
    // A format, a default and values of a string say nothing of an integer.
    'an integer over a string' => ['query', 'scalar', ['type' => 'integer']],
    'an integer over listed strings' => ['query', 'listed', ['type' => 'integer']],
    'an object over another object' => ['query', 'named', ['type' => 'object', 'properties' => ['b' => ['type' => 'string']], 'required' => ['b']]],
    'one key of an object, a parameter of its own' => ['query', 'filter[status]', ['type' => 'string']],
    'a header' => ['header', 'X-Shape', ['type' => 'string']],
    'an integer over a union, in a header' => ['header', 'X-Trace', ['type' => 'integer']],
    'a union over the same one, with its format' => ['query', 'letters', ['anyOf' => [['type' => 'string', 'const' => 'a'], ['type' => 'string', 'const' => 'b']], 'format' => 'uuid']],
    'a union over an integer' => ['query', 'number', ['anyOf' => [['type' => 'string', 'const' => 'a'], ['type' => 'string', 'const' => 'b']]]],
    'a cookie' => ['cookie', 'shape', ['type' => 'string']],
    'a path segment' => ['path', 'id', ['type' => 'string']],
    // An action naming no type has said nothing against its class's.
    'an action silent about the type' => ['query', 'silent', ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']]],
    'a refinement the action\'s type admits' => ['query', 'bounded', ['type' => 'string', 'format' => 'email']],
]);

it('keeps what the class says beside the type, and an example only where the type can hold it', function (): void {
    expect(($this->parameter)('query', 'shape')['description'])->toBe('From the class.')
        ->and(($this->parameter)('query', 'scalar'))->not->toHaveKey('example')
        ->and(($this->parameter)('query', 'number'))->not->toHaveKey('example')
        ->and(($this->parameter)('query', 'bounded')['example'])->toBe('b@example.com');
});

it('publishes one key of an object as the action types it', function (): void {
    // Nearest first, as a route's attributes are read.
    $filter = attributeParameters(
        [new QueryParameter('filter[status]', type: 'string'), new QueryParameter('filter[status]', type: 'list<int>', default: 3, example: 4)],
        static fn (OperationDraft $operation) => $operation->state(new ParameterFact('query', 'status', null, false, Contribution::integration('query-builder'), memberOf: 'filter')),
        new RepresentationPolicy(filterStyle: 'deepObject'),
    )['filter'];

    expect(array_diff_key($filter['schema']['properties']['status'], ['x-docuccino' => true]))->toBe(['type' => 'string']);
});

it('publishes the body an action states and nothing of its class\'s other body', function (): void {
    $body = function (string $status): array {
        $schema = $this->operation['responses'][$status]['content']['application/json']['schema'];
        unset($schema['x-docuccino']);

        return $schema;
    };

    expect($body('200'))->toBe(['type' => 'string'])
        ->and($this->operation['responses']['200']['description'])->toBe('From the class.')
        ->and($body('202'))->toBe(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($body('203'))->toBe(['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']]);
});
