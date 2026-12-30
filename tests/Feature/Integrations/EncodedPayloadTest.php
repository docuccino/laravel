<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Core\Inference\DType\PayloadStatusT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;
use Docuccino\Laravel\Support\FrameworkClasses;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\ArticleJsonApiResource;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\ReleaseResource;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AuthorData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\ComputedWrapData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\PageController;
use Docuccino\Laravel\Tests\Fixtures\TimacdonaldJsonApi\TimacdonaldArticleResource;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Router;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\PaginatedDataCollection;
use Spatie\LaravelData\Support\Wrapping\Wrap;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
 * `response()->json($object)` calls the object's `toJson()`. The envelope a resource or a Data object is sent in
 * is added by its own `toResponse()`, which only runs where the object itself is the response. So each published
 * body is checked against the one Laravel really builds.
 */
beforeEach(function (): void {
    bootLaravelData('data');

    $this->build = static function (DType ...$returned): array {
        $sites = array_map(static fn (DType $type): ReturnSite => new ReturnSite($type, new SourceLocation('')), $returned);
        $shape = static fn (string $key): ActionAnalysis => new ActionAnalysis(returns: [new ReturnSite(new ArrayShapeT([new ArrayShapeField($key, ScalarT::string())]), new SourceLocation(''))]);
        $engine = static fn (): TypeEngine => WorkbenchEngine::make(
            classOverrides: [
                AuthorData::class => new ClassMetadata(AuthorData::class, [new PropertyMetadata('name', ScalarT::string()), new PropertyMetadata('email', ScalarT::string())]),
                ComputedWrapData::class => new ClassMetadata(ComputedWrapData::class, [new PropertyMetadata('name', ScalarT::string())]),
            ],
            analysisOverrides: [
                PageController::class.'::index' => new ActionAnalysis(returns: array_values($sites)),
                ReleaseResource::class.'::toArray' => $shape('tag'),
                ReleaseResource::class.'::with' => $shape('version'),
                ArticleJsonApiResource::class.'::toAttributes' => $shape('title'),
                TimacdonaldArticleResource::class.'::toAttributes' => $shape('title'),
            ],
        );
        $result = localityBuild(static function (Router $router): void {
            $router->get('api/zz-pages', [PageController::class, 'index']);
        }, $engine);
        $document = $result->document->toArray();

        return [$document, $document['paths']['/api/zz-pages']['get']['responses']['200']['content'], $result->diagnostics];
    };

    // The keys of a published body, or of the items of a list of them.
    $this->shape = static function (array $document, array $schema): array {
        $schema = resolveSchema($document, $schema);

        return ($schema['type'] ?? null) === 'array'
            ? ['list', array_keys(resolveSchema($document, $schema['items'])['properties'])]
            : ['object', array_keys($schema['properties'] ?? [])];
    };
});

$author = static fn (): AuthorData => new AuthorData('a', 'a@example.com');
$article = static fn (): Model => (new class extends Model
{
    protected $table = 'articles';

    protected $guarded = [];
})->forceFill(['id' => 1, 'title' => 't', 'body' => 'b', 'tag' => 'v1']);

it('publishes the body Laravel encodes, without the envelope the object is sent in by itself', function (Closure $object, ClassT $type): void {
    $response = response()->json($object());
    $wire = $response->getData(true);
    [$document, $content] = ($this->build)(new ClassT(JsonResponse::class, [$type, new LiteralT(200)]));

    expect(array_keys($content))->toBe([$response->headers->get('Content-Type')]);
    [$kind, $keys] = ($this->shape)($document, $content['application/json']['schema']);

    // The oldest timacdonald/json-api we support encodes the attributes alone, and the document names none of them.
    if ($keys === []) {
        expect($type->fqcn)->toBe(TimacdonaldArticleResource::class)
            ->and($wire)->not->toHaveKey('attributes')
            ->and($kind)->toBe('object');

        return;
    }

    expect($kind)->toBe(array_is_list($wire) ? 'list' : 'object')
        ->and($keys)->toContain(...array_keys(array_is_list($wire) ? $wire[0] : $wire));
    if (! array_is_list($wire)) {
        expect(in_array('data', $keys, true))->toBe(array_key_exists('data', $wire));
    }
})->with([
    'a Data object' => [$author, new ClassT(AuthorData::class)],
    'a Data object with a wrap of its own' => [static fn () => $author()->wrap('author'), new ClassT(AuthorData::class, [new ClassT(Wrap::class, [new LiteralT('author')])])],
    'a Data collection' => [static fn () => new DataCollection(AuthorData::class, [$author()]), new ClassT(DataCollection::class, [new ClassT(AuthorData::class)])],
    // A page keeps its envelope wherever it is encoded.
    'a page of Data' => [static fn () => new PaginatedDataCollection(AuthorData::class, new LengthAwarePaginator([$author()], 1, 15)), new ClassT(PaginatedDataCollection::class, [new ClassT(AuthorData::class)])],
    'a page of Data under a key of its own' => [static fn () => (new PaginatedDataCollection(AuthorData::class, new LengthAwarePaginator([$author()], 1, 15)))->wrap('authors'), new ClassT(PaginatedDataCollection::class, [new ClassT(AuthorData::class), new ClassT(Wrap::class, [new LiteralT('authors')])])],
    'a resource' => [static fn () => new ReleaseResource($article()), new ClassT(ReleaseResource::class)],
    'a resource collection' => [static fn () => ReleaseResource::collection([$article()]), new ClassT(AnonymousResourceCollection::class, [new ClassT(ReleaseResource::class)])],
    'a page of resources' => [static fn () => ReleaseResource::collection(new LengthAwarePaginator([$article()], 1, 15)), new ClassT(AnonymousResourceCollection::class, [new ClassT(ReleaseResource::class)])],
    // Its `resolve()` puts the resource object under `data` itself, but `included` is its own rendering's.
    'a JSON:API resource' => [static fn () => new ArticleJsonApiResource($article()), new ClassT(ArticleJsonApiResource::class)],
    'a JSON:API resource collection' => [static fn () => ArticleJsonApiResource::collection([$article()]), new ClassT(AnonymousResourceCollection::class, [new ClassT(ArticleJsonApiResource::class)])],
    'a timacdonald resource' => [static fn () => new TimacdonaldArticleResource($article()), new ClassT(TimacdonaldArticleResource::class)],
]);

it('keeps the envelope of an object that renders itself, whatever status is stated after', function (ClassT $type, array $keys, array $after = [new LiteralT(200), new PayloadStatusT]): void {
    [$document, $content] = ($this->build)(new ClassT(JsonResponse::class, [$type, ...$after]));

    expect(($this->shape)($document, $content['application/json']['schema']))->toBe(['object', $keys]);
})->with([
    'a Data object' => [new ClassT(AuthorData::class), ['data']],
    'a resource' => [new ClassT(ReleaseResource::class), ['data', 'version']],
    // `$data->toResponse($request)`: what the engine reads of it where no status is stated.
    'a Data object asked for its response' => [new ClassT(AuthorData::class), ['data'], []],
    'a Data object asked for its response, through a helper' => [new ClassT(AuthorData::class), ['data'], [new PayloadStatusT]],
]);

it('sends the envelope Laravel sends where a Data object is asked for its response', function (): void {
    expect((new AuthorData('a', 'a@example.com'))->toResponse(request())->getData(true))->toHaveKey('data')
        ->and((new AuthorData('a', 'a@example.com'))->toResponse(request())->setStatusCode(202)->getData(true))->toHaveKey('data');
});

it('unwraps an encoded object that may be null', function (): void {
    [$document, $content] = ($this->build)(new ClassT(JsonResponse::class, [UnionT::of([new ClassT(AuthorData::class), new NullT]), new LiteralT(200)]));
    $branches = $content['application/json']['schema']['anyOf'];

    expect(array_filter($branches, static fn (array $branch): bool => ($branch['type'] ?? null) === 'null'))->toHaveCount(1);
    expect(resolveSchema($document, $branches[0])['properties'])->toHaveKeys(['name', 'email']);
});

it('publishes both bodies of an action that returns the object and encodes it', function (): void {
    [$document, $content] = ($this->build)(new ClassT(AuthorData::class), new ClassT(JsonResponse::class, [new ClassT(AuthorData::class), new LiteralT(200)]));
    $bodies = array_map(fn (array $branch): array => ($this->shape)($document, $branch)[1], $content['application/json']['schema']['anyOf']);

    expect($bodies)->toEqualCanonicalizing([['data'], ['name', 'email']]);
});

it('publishes one body where returning the object and encoding it send the same', function (): void {
    bootLaravelData(null);
    [$document, $content] = ($this->build)(new ClassT(AuthorData::class), new ClassT(JsonResponse::class, [new ClassT(AuthorData::class), new LiteralT(200)]));

    expect($content['application/json']['schema'])->not->toHaveKey('anyOf')
        ->and(($this->shape)($document, $content['application/json']['schema'])[1])->toBe(['name', 'email']);
});

it('publishes the body an exception renderer sends, in the envelope only where the object renders itself', function (array $status, array $members): void {
    $render = registerRenderCallback(
        static fn (NotFoundHttpException $e) => null,
        NotFoundHttpException::class,
    );
    app()->instance(TypeEngine::class, WorkbenchEngine::make(
        [$render => new ActionAnalysis(returns: [new ReturnSite(new ClassT(JsonResponse::class, [new ClassT(AuthorData::class), ...$status]), new SourceLocation(''))])],
        classOverrides: [AuthorData::class => new ClassMetadata(AuthorData::class, [new PropertyMetadata('name', ScalarT::string()), new PropertyMetadata('email', ScalarT::string())])],
    ));

    $document = generateDocument()->document->toArray();
    $response = resolveResponse($document, $document['paths']['/api/forms/{form}']['get']['responses']['404']);

    expect(($this->shape)($document, $response['content']['application/json']['schema'])[1])->toBe($members);
})->with([
    'encoded' => [[new LiteralT(404)], ['name', 'email']],
    'asked for its response' => [[], ['data']],
    'asked for its response, with a header' => [[new PayloadStatusT, new LiteralT('application/json')], ['data']],
    'asked for its response, at a status' => [[new LiteralT(404), new PayloadStatusT], ['data']],
]);

it('reports no doubt about an envelope that is not sent', function (): void {
    $type = new ClassT(ComputedWrapData::class);

    expect(diagnosticsCoded(($this->build)($type)[2], 'spatie-data.root-wrap-unsettled'))->toHaveCount(1)
        ->and(diagnosticsCoded(($this->build)(new ClassT(JsonResponse::class, [$type, new LiteralT(200)]))[2], 'spatie-data.root-wrap-unsettled'))->toBe([]);
});

it('tells an object an action encodes from one that renders itself', function (string $method, string $payload, bool $rendered): void {
    ensureFixtureAvailable(FixtureRunner::available());

    $type = ActionAnalysis::fromArray(FixtureRunner::analyzeMany(
        'app/Http/Controllers/EncodedBodyController.php',
        'App\\Http\\Controllers\\EncodedBodyController',
        [$method],
    )[$method])->returns[0]->type;

    expect($type->fqcn)->toBe(JsonResponse::class)
        ->and($type->typeArgs[0]->fqcn)->toBe($payload)
        ->and(FrameworkClasses::isEncoded(FrameworkClasses::sentBy($type, $type->typeArgs[0])))->toBe(! $rendered);
})->with([
    'response()->json($data)' => ['data', 'App\\Data\\AuthorData', false],
    'response()->json($data, 201)' => ['dataWithStatus', 'App\\Data\\AuthorData', false],
    'new JsonResponse($data, 202)' => ['constructed', 'App\\Data\\AuthorData', false],
    'response()->json($collection)' => ['dataCollection', DataCollection::class, false],
    'response()->json($resource)' => ['resource', 'App\\Http\\Resources\\UserResource', false],
    '$resource->response()->setData($data)' => ['replaced', 'App\\Data\\AuthorData', false],
    '$resource->response()->setStatusCode($unread)' => ['unreadStatus', 'App\\Http\\Resources\\UserResource', true],
    'response()->json($data) in a variable' => ['encodedThroughVariable', 'App\\Data\\AuthorData', false],
    'response()->json($data) in a helper' => ['encodedThroughHelper', 'App\\Data\\AuthorData', false],
    '$data->toResponse()' => ['selfSent', 'App\\Data\\AuthorData', true],
    '$data->toResponse()->setStatusCode(202)' => ['selfSentWithStatus', 'App\\Data\\AuthorData', true],
    '$data->toResponse() in a variable' => ['selfSentThroughVariable', 'App\\Data\\AuthorData', true],
    '$data->toResponse() in a helper' => ['selfSentThroughHelper', 'App\\Data\\AuthorData', true],
    '$data->toResponse()->header()' => ['selfSentWithHeader', 'App\\Data\\AuthorData', true],
    '$collection->toResponse()' => ['selfSentCollection', DataCollection::class, true],
    '$resource->toResponse()' => ['selfSentResource', 'App\\Http\\Resources\\UserResource', true],
    '$resource->toResponse()->setStatusCode(202)' => ['selfSentResourceWithStatus', 'App\\Http\\Resources\\UserResource', true],
])->group('fixture');
