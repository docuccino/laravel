<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Laravel\Integrations\SpatieData\DataClassReflector;
use Docuccino\Laravel\Support\LaravelActionHooks;
use Docuccino\Laravel\Tests\Fixtures\AdoptedUnion\AnswerController;
use Docuccino\Laravel\Tests\Fixtures\AdoptedUnion\AnswerRequest;
use Docuccino\Laravel\Tests\Fixtures\ConditionalPresence\ProfileController;
use Docuccino\Laravel\Tests\Fixtures\ConditionalPresence\StoreProfileRequest;
use Docuccino\Laravel\Tests\Fixtures\CopiedInputs\InlineCopyController;
use Docuccino\Laravel\Tests\Fixtures\DescribedNotes\ListingController;
use Docuccino\Laravel\Tests\Fixtures\DescribedNotes\ListingRequest;
use Docuccino\Laravel\Tests\Fixtures\DescribedNotes\RangeData;
use Docuccino\Laravel\Tests\Fixtures\DescribedNotes\RangeDataController;
use Docuccino\Laravel\Tests\Fixtures\DescribedNotes\TypeDescribedListingRequest;
use Docuccino\Laravel\Tests\Fixtures\LaravelActions\RecordNoteAction;
use Docuccino\Laravel\Tests\Fixtures\MockHints\ProfileController as HintedController;
use Docuccino\Laravel\Tests\Fixtures\MockHints\ProfileRequest;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Workbench\App\Http\Controllers\NotesController;
use Workbench\App\Http\Requests\SubmitNoteRequest;

/*
 * What a request may send, written as a bundle and read back: the same document and the same diagnostics, whether
 * the rules are of a body or of a query, and whatever an author said of a field of either.
 */
beforeEach(function (): void {
    bootLaravelData(null);
    $of = static fn (string $class, string $method, array $given = []): array => [
        "{$class}::{$method}" => TraceScript::forMethod((string) (new ReflectionClass($class))->getFileName(), $class, $method, $given),
    ];
    $shape = static fn (array $rules): ActionAnalysis => new ActionAnalysis(returns: [new ReturnSite(new ArrayShapeT(array_map(
        static fn (string $key, string $rule): ArrayShapeField => new ArrayShapeField($key, new LiteralT($rule)),
        array_keys($rules),
        $rules,
    )), new SourceLocation(''))]);
    $optional = UnionT::of([ScalarT::string(), new ClassT(DataClassReflector::OPTIONAL)]);
    $hook = ['request' => new ClassT(LaravelActionHooks::ACTION_REQUEST)];

    app()->instance(TypeEngine::class, WorkbenchEngine::make(
        analysisOverrides: [
            ProfileRequest::class.'::rules' => $shape((new ProfileRequest)->rules()),
            RecordNoteAction::class.'::rules' => $shape((new RecordNoteAction)->rules()),
        ],
        classOverrides: [RangeData::class => new ClassMetadata(RangeData::class, [
            new PropertyMetadata('from', ScalarT::string()),
            new PropertyMetadata('until', $optional, summary: 'End of the range.'),
            new PropertyMetadata('kind', $optional),
            new PropertyMetadata('nickname', $optional),
        ])],
        traceOverrides: [
            ...$of(ListingRequest::class, 'rules'),
            ...$of(TypeDescribedListingRequest::class, 'rules'),
            ...$of(StoreProfileRequest::class, 'rules'),
            ...$of(AnswerRequest::class, 'rules'),
            ...$of(SubmitNoteRequest::class, 'rules'),
            ...$of(SubmitNoteRequest::class, 'prepareForValidation', ['this' => new ClassT(SubmitNoteRequest::class)]),
            ...$of(RecordNoteAction::class, 'asController', $hook),
            ...$of(RecordNoteAction::class, 'prepareForValidation', $hook),
            ...$of(InlineCopyController::class, 'store', ['request' => new ClassT(Request::class)]),
        ],
    ));

    /** @var Router $router */
    $router = app('router');
    $router->get('api/requests/listings', [ListingController::class, 'index']);
    $router->get('api/requests/listings/search', [ListingController::class, 'search']);
    $router->post('api/requests/listings', [ListingController::class, 'store']);
    $router->post('api/requests/listings/create', [ListingController::class, 'create']);
    $router->get('api/requests/ranges', [RangeDataController::class, 'index']);
    $router->post('api/requests/ranges', [RangeDataController::class, 'store']);
    $router->post('api/requests/profiles', [ProfileController::class, 'store']);
    $router->get('api/requests/hinted', [HintedController::class, 'index']);
    $router->post('api/requests/hinted', [HintedController::class, 'store']);
    $router->post('api/requests/answers', [AnswerController::class, 'store']);
    $router->post('api/requests/answers/patched', [AnswerController::class, 'storeMismatched']);
    // A field of the body that is read from a header, from the query or from the path.
    $router->get('api/requests/notes/{note}', [NotesController::class, 'showNote']);
    $router->post('api/requests/notes/{note}', [NotesController::class, 'submitNote']);
    $router->put('api/requests/notes/{note}', [NotesController::class, 'replayNote']);
    $router->post('api/requests/actions', RecordNoteAction::class);
    $router->post('api/requests/inline', [InlineCopyController::class, 'store']);
    setDocuments(['requests' => ['info' => ['title' => 'requests', 'version' => '1.0.0'], 'routes' => ['include' => ['api/requests/*']]]]);
});

afterEach(function (): void {
    removeFragmentCacheDirs('request-facts');
});

/** @return array<string, list<array<string, mixed>>> */
$facts = static fn (string $json, string $kind): array => array_map(
    static fn (array $operation): array => array_values(array_filter($operation['facts'], static fn (array $fact): bool => $fact['fact'] === $kind)),
    array_column(array_map(static fn (array $operation): array => [...$operation, 'at' => $operation['method'].' '.$operation['path']], json_decode($json, true)['operations']), null, 'at'),
);

it('builds the same document from its facts, cold, warm and in parallel', function (): void {
    expectSameFromBundle('requests', 'request-facts');
});

/** Without this the test above would pass on a stand-in that ignored what it was given. */
it('publishes no body where the bundle states none', function (): void {
    [$json, [$direct]] = BundledBuild::collect('requests');
    $bundle = json_decode($json);
    foreach ($bundle->operations as $operation) {
        $operation->facts = array_values(array_filter($operation->facts, static fn (stdClass $fact): bool => $fact->fact !== 'body'));
    }
    $built = BundledBuild::publish(BundledBuild::read((string) json_encode($bundle), 'requests'), 'requests');

    expect($direct)->toContain('"requestBody"')
        ->and($built)->not->toContain('"requestBody"');
});

it('states the same rules as a body where one is sent, and as parameters where none is', function () use ($facts): void {
    [$json] = BundledBuild::collect('requests');
    $bodies = $facts($json, 'body');
    $parameters = $facts($json, 'parameter');
    $path = '/api/requests/listings/search';

    // The type every operation that takes it names.
    expect($bodies['POST /api/requests/listings/create'])->toHaveCount(1)
        ->and($bodies['POST /api/requests/listings/create'][0])->toMatchArray([
            'affects' => 'body', 'producer' => 'integration:form-request', 'layer' => 'integration',
            'type' => ['kind' => 'ref', 'type' => 'TypeDescribedListingRequest'], 'mediaTypes' => ['application/json'],
        ])
        ->and($bodies["GET {$path}"])->toBe([])
        ->and(array_column($parameters["GET {$path}"], 'presence', 'name'))->toBe([
            'from' => 'required', 'until' => 'optional', 'name' => 'optional', 'stage' => 'optional', 'kind' => 'optional', 'nickname' => 'optional',
        ]);

    // What no limit can say is said in words, apart from the description, so that an author's own leaves it standing.
    $named = array_column($parameters["GET {$path}"], null, 'name');
    expect($named['until']['constraints'][0])->toMatchArray(['is' => 'note'])
        ->and($named['nickname']['constraints'][0])->toMatchArray(['is' => 'note']);

    // An author who says something of a field states the whole body again, over what was found.
    expect(array_column($bodies['POST /api/requests/listings'], 'layer'))->toBe(['integration', 'attribute'])
        ->and($bodies['POST /api/requests/listings'][1]['schema']['properties']['until']['description'])->toStartWith('End of the range.')
        ->and(json_encode($bodies))->not->toContain('"notes"');
});

it('states a rule of a field that a header supplies as one of that header', function () use ($facts): void {
    [$json] = BundledBuild::collect('requests');
    $headers = array_values(array_filter($facts($json, 'parameter')['POST /api/requests/actions'], static fn (array $fact): bool => $fact['affects'] === 'header'));

    expect(array_column($headers, 'producer'))->toBe(['integration:request', 'integration:form-request'])
        ->and($headers[1])->toMatchArray(['name' => 'Idempotency-Key', 'specificity' => 1, 'presence' => 'required'])
        ->and($headers[1]['schema'])->toMatchArray(['type' => 'string', 'format' => 'uuid']);
});
