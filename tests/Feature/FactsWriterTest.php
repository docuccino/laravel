<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RouteNotes;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\ResponseExamplesFact;
use Docuccino\Core\Facts\ResponseFact;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Links\DeclaredLink;
use Docuccino\Core\Links\OperationLinks;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Core\Provenance\MessagePaths;
use Docuccino\Core\Workflows\DeclaredSteps;
use Docuccino\Laravel\Facts\FactsWriter;

/*
 * One value too deep to read would cost the whole bundle, so the writer leaves it out and says where it was. Whatever it
 * does not report is read, at any depth a document can have and past it.
 */
it('writes nothing that cannot be read, and says where it was', function (Closure $write, string $place): void {
    $nested = static fn (int $depth): array => array_reduce($depth === 0 ? [] : range(1, $depth), static fn (array $inner): array => ['type' => 'object', 'properties' => ['a' => $inner]], ['type' => 'string']);
    $sent = $reported = 0;
    foreach (range(0, 130) as $depth) {
        [$operation, $components, $notes] = [OperationDraft::keepingFacts(), new ComponentRegistry, new RouteNotes];
        $operation->response('200')->setDescription('Fine.', Contribution::integration('shop'));
        $write($operation, $nested($depth), $depth, $components, $notes);
        $fragment = new OperationFragment('/orders', 'get', $operation->freeze(), 'GET /orders', componentSchemas: $components->schemas(), componentResponses: $components->responses(), notes: $notes->all(), facts: $operation->factData(), handler: 'App\Orders');

        $problems = new ValueReader;
        $json = FactsWriter::write([$fragment], $components, new DocumentConfig('default', []), app(MessagePaths::class), problems: $problems);
        $bundle = FactsBundle::read($json);
        if ($problems->problems() === []) {
            expect($bundle->problems())->toBe([], "depth {$depth}");
            $sent++;
        } else {
            expect($problems->problems()[0])->toStartWith($place)->toContain(' deep.');
            $reported++;
        }
        // The rest of the operation is there either way.
        expect($bundle->facts('GET', '/orders'))->not->toBeNull("depth {$depth}");
    }

    expect($sent)->toBeGreaterThan(20)->and($reported)->toBeGreaterThan(5);
})->with([
    'a chain of properties' => [static function (OperationDraft $on, array $nested, int $depth): void {
        $schema = $on->response('200')->content('application/json');
        for ($i = 0; $i < $depth; $i++) {
            $schema = $schema->property('a');
        }
        $schema->set('type', 'string', Contribution::integration('shop'));
    }, 'GET /orders /responses/200/content/application~1json/schema/properties/a'],
    'a whole shape' => [static fn (OperationDraft $on, array $nested) => $on->response('200')->content('application/json')->declareShape($nested, Contribution::integration('shop')), 'GET /orders /responses/200/content/application~1json/schema'],
    'an example' => [static fn (OperationDraft $on, array $nested) => $on->parameter('query', 'a')->schema()->set('example', $nested, Contribution::integration('shop')), 'GET /orders /parameters/query:a/schema/example'],
    'a member of its own' => [static fn (OperationDraft $on, array $nested) => $on->set('x-deep', $nested, Contribution::integration('shop')), 'GET /orders /x-deep'],
    'a body' => [static fn (OperationDraft $on, array $nested) => $on->set('requestBody', ['content' => ['application/json' => ['schema' => $nested]]], Contribution::integration('shop')), 'GET /orders /requestBody'],
    'an answer that was stated' => [static fn (OperationDraft $on, array $nested) => $on->state(new ResponseFact('200', Contribution::inference(), mediaType: 'application/json', schema: $nested)), 'GET /orders response:200'],
    'an example that was stated' => [static fn (OperationDraft $on, array $nested) => $on->state(new ResponseExamplesFact('200', 'application/json', Contribution::inference(), ['example' => $nested])), 'GET /orders response:200'],
    'a component' => [static fn (OperationDraft $on, array $nested, int $depth, ComponentRegistry $components) => $on->set('x-deep', $components->reference('Deep', $nested), Contribution::integration('shop')), 'types.Deep'],
    'a shared response' => [static fn (OperationDraft $on, array $nested, int $depth, ComponentRegistry $components) => $on->response('409')->set('$ref', $components->referenceResponse('Deep', ['description' => 'Deep.', 'content' => ['application/json' => ['schema' => $nested]]])['$ref'], Contribution::integration('shop')), 'responses.Deep'],
    'a step of a workflow' => [static fn (OperationDraft $on, array $nested, int $depth, ComponentRegistry $components, RouteNotes $notes) => DeclaredSteps::record($notes, 'GET /orders', 'buy', ['id' => 'list', 'order' => 1, 'body' => $nested]), 'GET /orders workflowSteps[0]'],
    'the links of an operation' => [static fn (OperationDraft $on, array $nested, int $depth, ComponentRegistry $components, RouteNotes $notes) => $notes->record(OperationLinks::CHANNEL, 'GET /orders', (new OperationLinks(declared: [new DeclaredLink('GET /other', ['a' => $nested])]))->toJson()), 'GET /orders links'],
]);

it('reads no operation as open to all where what it asks for is too deep to send', function (Closure $write, string $member): void {
    $operation = OperationDraft::keepingFacts();
    $write($operation, array_reduce(range(1, 130), static fn (array $inner): array => ['a' => $inner], []));
    $deep = new OperationFragment('/orders', 'get', $operation->freeze(), 'GET /orders', facts: $operation->factData(), handler: 'App\Orders');
    $other = new OperationFragment('/other', 'get', OperationDraft::keepingFacts()->freeze(), 'GET /other', facts: [], handler: 'App\Other');

    $problems = new ValueReader;
    $bundle = FactsBundle::read(FactsWriter::write([$deep, $other], new ComponentRegistry, new DocumentConfig('default', []), app(MessagePaths::class), problems: $problems));

    expect($problems->problems())->toContain("GET /orders {$member} nests more than 112 deep.")
        ->and($bundle->facts('GET', '/orders'))->toBeNull()
        ->and($bundle->facts('GET', '/other'))->not->toBeNull();
})->with([
    'security' => [static fn (OperationDraft $on, array $nested) => $on->set('security', [['Deep' => $nested]], Contribution::integration('shop')), 'security'],
    'authorization' => [static fn (OperationDraft $on, array $nested) => $on->set('x-permissions', [['type' => 'role', 'values' => $nested]], Contribution::integration('shop')), 'authorization'],
]);

/*
 * What is not published has no say in what the published is called. Which of two routes of one path that is, the writer
 * settles before there is a document, whatever order it is given them in.
 */
it('calls what the document publishes by its own name, whatever a route with no place in it asks for', function (bool $reversed): void {
    $components = new ComponentRegistry;
    $fragment = static function (string $path, string $says) use ($components): OperationFragment {
        $operation = OperationDraft::keepingFacts();
        $slot = $components->registerResponse('Problem', ['description' => $says]);
        $operation->response('409')->set('$ref', '#/components/responses/'.$slot, Contribution::integration('shop'));

        return new OperationFragment($path, 'get', $operation->freeze(), 'GET '.$path, componentResponses: [$slot => $components->responses()[$slot]], facts: $operation->factData(), handler: 'App\Orders');
    };
    // The one with no place is registered first, so it has the name as its slot.
    $fragments = [$fragment('/orders/{b}', 'Refused.'), $fragment('/orders/{a}', 'Published.')];
    $sent = json_decode(FactsWriter::write($reversed ? array_reverse($fragments) : $fragments, $components, new DocumentConfig('default', []), app(MessagePaths::class)), true);

    expect($sent['responses']['Problem'])->toBe(['description' => 'Published.'])
        ->and($sent['responses'])->toHaveCount(2)
        ->and($sent)->not->toHaveKey('diagnostics')
        ->and(array_column($sent['operations'], 'path'))->toBe(['/orders/{a}', '/orders/{b}'])
        // What was found is left as it was, for whoever makes the document of it.
        ->and($components->responses())->toHaveCount(2);
})->with(['as found' => [false], 'the other way about' => [true]]);
