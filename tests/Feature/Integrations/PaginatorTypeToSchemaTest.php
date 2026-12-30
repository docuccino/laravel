<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Context\RouteDependencies;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\NullTypeEngine;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;
use Docuccino\Laravel\Integrations\Support\PaginatorTypeToSchema;
use Docuccino\Laravel\Tests\Fixtures\Pagination\ArticlePaginator;
use Docuccino\Laravel\Tests\Fixtures\Pagination\BarePagesController;
use Docuccino\Laravel\Tests\Fixtures\Pagination\CompactPaginator;
use Docuccino\Laravel\Tests\Fixtures\Pagination\UnnumberedPaginator;
use Docuccino\Laravel\Tests\Fixtures\PlainSides\Reply;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AuthorData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AuthorPageData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\PageController;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\PaginatedCollectionController;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Contracts\Pagination\CursorPaginator as CursorPaginatorContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Contracts\Pagination\Paginator as PaginatorContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Routing\Router;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Opis\JsonSchema\Validator;
use Spatie\LaravelData\PaginatedDataCollection;

/*
 * A paginator returned with no resource collection around it, checked against the page the framework sends for
 * it: a real query, paginated and rendered by the router. The framework, not the mapper, states the answer.
 */
beforeEach(function (): void {
    $this->item = new ArrayShapeT([new ArrayShapeField('id', ScalarT::int()), new ArrayShapeField('title', ScalarT::string())]);

    // Written out in place, so what is published can be read and validated on its own.
    $this->published = static fn (DType $type): array => (new SchemaConverter(
        [new PaginatorTypeToSchema, ...DefaultTypeMappers::all()],
        new NullTypeEngine,
        new ComponentRegistry,
        new RepresentationPolicy(paginationComponents: false),
    ))->toSchema($type)->schema;

    $this->accepts = static fn (array $schema, mixed $body): bool => (new Validator)
        ->validate($body, json_decode((string) json_encode($schema)))->isValid();

    /**
     * The routes and the engine for these actions.
     *
     * @param  array<string, DType>  $returns  route => what its action returns
     */
    $this->script = static function (array $returns, array $classes = []): array {
        bootLaravelData('data');
        $actions = [
            'authors' => [BarePagesController::class, 'authors'],
            'author-feed' => [BarePagesController::class, 'authorFeed'],
            'articles' => [BarePagesController::class, 'articles'],
            'labels' => [BarePagesController::class, 'labels'],
            'author-pages' => [PaginatedCollectionController::class, 'index'],
            'page' => [PageController::class, 'index'],
        ];
        $analyses = [];
        foreach ($returns as $route => $type) {
            $analyses[implode('::', $actions[$route])] = new ActionAnalysis(returns: [new ReturnSite($type, new SourceLocation(''))]);
        }

        return [static function (Router $router) use ($returns, $actions): void {
            foreach (array_keys($returns) as $route) {
                $router->get('api/zz-'.$route, $actions[$route]);
            }
        }, static fn (): TypeEngine => WorkbenchEngine::make(classOverrides: [
            AuthorData::class => new ClassMetadata(AuthorData::class, [new PropertyMetadata('name', ScalarT::string()), new PropertyMetadata('email', ScalarT::string())]),
            ...$classes,
        ], analysisOverrides: $analyses)];
    };
    $this->build = fn (array $returns, array $classes = []): array => emittedArray(localityBuild(...($this->script)($returns, $classes)));

    $this->body = static fn (array $document, string $route): array => stripDocuccinoRecursive($document['paths']['/api/zz-'.$route]['get']['responses']['200']['content']['application/json']['schema']);
});

$authors = static fn (string $paginator = LengthAwarePaginator::class): ClassT => new ClassT($paginator, [ScalarT::int(), new ClassT(AuthorData::class)]);

it('publishes the page Laravel sends, every member of it and no other', function (string $terminal, string $paginator): void {
    config()->set('database.default', 'pages');
    config()->set('database.connections.pages', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    Schema::create('posts', static function (Blueprint $table): void {
        $table->id();
        $table->string('title');
    });
    $send = function (?string $query) use ($terminal): object {
        app('router')->get('zz-sent', static fn () => DB::table('posts')->orderBy('id')->{$terminal}(2));

        return json_decode((string) $this->get('zz-sent'.$query)->assertOk()->getContent());
    };

    $pages = ['empty' => $send(null)];
    DB::table('posts')->insert(array_map(static fn (int $id): array => ['title' => 'Post '.$id], range(1, 60)));
    $pages['first'] = $send(null);
    $pages['middle'] = $terminal === 'cursorPaginate' ? $send('?cursor='.$pages['first']->next_cursor) : $send('?page=15');
    $pages['last'] = $terminal === 'cursorPaginate' ? $send('?cursor='.(new Cursor(['id' => 58]))->encode()) : $send('?page=30');

    $schema = ($this->published)(new ClassT($paginator, [ScalarT::int(), $this->item]));
    $members = array_keys($schema['properties']);
    sort($members);

    foreach ($pages as $page) {
        $sent = array_keys((array) $page);
        sort($sent);
        expect($members)->toBe($sent)
            ->and(($this->accepts)($schema, $page))->toBeTrue();
    }
    expect($pages['empty']->data)->toBe([])
        ->and($pages['middle']->data)->toHaveCount(2)
        ->and($schema['required'])->toEqualCanonicalizing($members);

    foreach ($schema['properties'] as $member => $property) {
        // Null is admitted exactly where some page sends it. Laravel types `path()` as nullable, so it stays so.
        $null = array_filter($pages, static fn (object $page): bool => $page->{$member} === null) !== [];
        expect(in_array('null', (array) $property['type'], true))->toBe($null || $member === 'path', $member);
    }

    // The items are the type argument's.
    $wrong = clone $pages['middle'];
    $wrong->data = [(object) ['id' => 'seven', 'title' => 'Post 7']];
    expect(($this->accepts)($schema, $wrong))->toBeFalse();
})->with([
    'paginate()' => ['paginate', LengthAwarePaginator::class],
    'simplePaginate()' => ['simplePaginate', Paginator::class],
    'cursorPaginate()' => ['cursorPaginate', CursorPaginator::class],
]);

it('publishes every entry a page can hold in its list of links', function (): void {
    $schema = ($this->published)(new ClassT(LengthAwarePaginator::class, [ScalarT::int(), $this->item]))['properties']['links']['items'];
    // A page far from both ends, so the list has the gap entry too.
    $links = json_decode((string) json_encode((new LengthAwarePaginator([], 300, 2, 75))->toArray()['links']));

    expect(array_column($links, 'label'))->toContain('...')
        ->and(array_keys($schema['properties']))->toContain(...array_keys((array) $links[1]));
    foreach ($links as $link) {
        expect(($this->accepts)($schema, $link))->toBeTrue()
            ->and(array_diff(array_keys((array) $link), array_keys($schema['properties'])))->toBe([])
            ->and(array_diff($schema['required'], array_keys((array) $link)))->toBe([]);
    }
});

it('reads each paginator type as the page an instance of it sends', function (string $type, array $pages): void {
    $args = [ScalarT::int(), $this->item];
    $expected = array_map(fn (string $page): array => ($this->published)(new ClassT($page, $args)), $pages);
    $schema = ($this->published)(new ClassT($type, $args));

    expect(count($expected) === 1 ? [$schema] : $schema['anyOf'])->toEqualCanonicalizing($expected);
})->with([
    [LengthAwarePaginatorContract::class, [LengthAwarePaginator::class]],
    [CursorPaginatorContract::class, [CursorPaginator::class]],
    [AbstractCursorPaginator::class, [CursorPaginator::class]],
    // Either page satisfies these, and they carry different members.
    [PaginatorContract::class, [Paginator::class, LengthAwarePaginator::class]],
    [AbstractPaginator::class, [Paginator::class, LengthAwarePaginator::class]],
]);

it('claims the framework\'s page of an application\'s paginator only where the framework\'s methods send it', function (): void {
    $args = [ScalarT::int(), $this->item];
    $page = ($this->published)(new ClassT(LengthAwarePaginator::class, $args));
    $anonymous = new class([], 0, 15) extends LengthAwarePaginator
    {
        public function jsonSerialize(): array
        {
            return [];
        }
    };

    expect(($this->published)(new ClassT(ArticlePaginator::class, $args)))->toBe($page)
        // One that sends something else is published as anything at all, and accepts what it sends.
        ->and(($this->published)(new ClassT(CompactPaginator::class, $args)))->toBe([])
        ->and(($this->published)(new ClassT(UnnumberedPaginator::class, $args)))->toBe([])
        ->and(($this->published)(new ClassT($anonymous::class, $args)))->toBe([])
        // Nor is one with no array form of its own the framework's page.
        ->and(($this->published)(new ClassT((new class extends AbstractPaginator {})::class, $args)))->toBe([]);
});

it('keys a build on an application\'s paginator, whose own methods decide the page', function (string $class): void {
    $dependencies = new RouteDependencies;
    (new SchemaConverter([new PaginatorTypeToSchema], new NullTypeEngine, new ComponentRegistry, dependencies: $dependencies))->toSchema(new ClassT($class));

    expect($dependencies->files())->toContain((new ReflectionClass($class))->getFileName());
})->with([ArticlePaginator::class, CompactPaginator::class]);

it('states the items only as far as the type arguments do', function (array $args, array $data): void {
    expect(($this->published)(new ClassT(LengthAwarePaginator::class, $args))['properties']['data'])->toBe($data);
})->with([
    'key and item' => [[ScalarT::int(), ScalarT::string()], ['type' => 'array', 'items' => ['type' => 'string']]],
    // `@return LengthAwarePaginator<Post>`, as a docblock may write it.
    'the item alone' => [[ScalarT::string()], ['type' => 'array', 'items' => ['type' => 'string']]],
    'none' => [[], ['type' => 'array', 'items' => []]],
    // Kept string keys are sent as an object, or as `[]` where there are none.
    'string keys' => [[ScalarT::string(), ScalarT::bool()], ['type' => ['array', 'object'], 'items' => ['type' => 'boolean'], 'additionalProperties' => ['type' => 'boolean']]],
]);

it('does not read the arguments of an application\'s paginator as a key and an item unless there are two', function (): void {
    expect(($this->published)(new ClassT(ArticlePaginator::class, [ScalarT::string()]))['properties']['data'])->toBe(['type' => 'array', 'items' => []]);
});

it('names a bare page after its item, apart from the page a collection sends', function () use ($authors): void {
    $document = ($this->build)([
        'authors' => $authors(),
        'author-feed' => $authors(CursorPaginator::class),
        'author-pages' => new ClassT(PaginatedDataCollection::class, [ScalarT::int(), new ClassT(AuthorData::class)]),
        'labels' => new ClassT(LengthAwarePaginator::class, [ScalarT::int(), $this->item]),
    ]);
    $schemas = $document['components']['schemas'];

    expect(($this->body)($document, 'authors'))->toBe(['$ref' => '#/components/schemas/AuthorDataPaginator'])
        ->and(($this->body)($document, 'author-feed'))->toBe(['$ref' => '#/components/schemas/AuthorDataCursorPaginator'])
        ->and(($this->body)($document, 'author-pages'))->toBe(['$ref' => '#/components/schemas/AuthorDataPage'])
        ->and($schemas['AuthorDataPaginator']['properties']['data'])->toBe(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/AuthorData']])
        ->and($schemas['AuthorDataPaginator']['properties'])->toHaveKey('total')
        ->and($schemas['AuthorDataPage']['properties'])->toHaveKey('meta')
        // An item with no name leaves the page on the operation.
        ->and(($this->body)($document, 'labels')['properties']['data']['items']['properties'])->toHaveKeys(['id', 'title'])
        ->and($schemas)->not->toHaveKeys(['LengthAwarePaginator', 'CursorPaginator']);

    // What a page is called and holds is the same with none of the others there.
    $alone = ($this->build)(['authors' => $authors()]);
    expect($alone['components']['schemas']['AuthorDataPaginator'])->toBe($schemas['AuthorDataPaginator'])
        ->and($alone['paths']['/api/zz-authors'])->toBe($document['paths']['/api/zz-authors']);
});

it('publishes a page of string keys on its own operation, whichever route comes first', function (string $keyed, string $listed) use ($authors): void {
    $strings = new ClassT(LengthAwarePaginator::class, [ScalarT::string(), new ClassT(AuthorData::class)]);
    $both = [$keyed => $strings, $listed => $authors()];
    $document = ($this->build)($both);
    $alone = ($this->build)([$listed => $authors()]);

    expect(($this->body)($document, $keyed)['properties']['data']['type'])->toBe(['array', 'object'])
        ->and(($this->body)($document, $listed))->toBe(['$ref' => '#/components/schemas/AuthorDataPaginator'])
        ->and($document['components']['schemas']['AuthorDataPaginator']['properties']['data']['type'])->toBe('array')
        // The list's page is what it is with no such route there.
        ->and($document['components']['schemas']['AuthorDataPaginator'])->toBe($alone['components']['schemas']['AuthorDataPaginator'])
        ->and($document['paths']['/api/zz-'.$listed])->toBe($alone['paths']['/api/zz-'.$listed]);

    // Added to a warm cache, it builds what a cold build does.
    [, $engine] = ($this->script)($both);
    assertWarmEqualsCold(($this->script)([$listed => $authors()])[0], ($this->script)($both)[0], $engine);
})->with([['authors', 'labels'], ['labels', 'authors']]);

it('keeps a page in a request off the component of the page a response sends', function (): void {
    $registry = new ComponentRegistry;
    // `likes` has a default: always there in a response, optional in a request, so the item has a component for each.
    $engine = new StubTypeEngine(classes: [Reply::class => new ClassMetadata(Reply::class, [new PropertyMetadata('likes', ScalarT::int(), initialised: true)])]);
    $convert = static fn (bool $request): array => (new SchemaConverter([new PaginatorTypeToSchema, ...DefaultTypeMappers::all()], $engine, $registry, request: $request))->toSchema(new ClassT(LengthAwarePaginator::class, [ScalarT::int(), new ClassT(Reply::class)]))->schema;

    $sent = $convert(true);
    $slot = basename($convert(false)['$ref']);
    $page = $registry->schemas()[$slot];

    expect($sent['properties']['data']['items'])->toHaveKey('$ref')
        ->and($page['properties']['data']['items'])->toHaveKey('$ref')
        ->and($page['properties']['data']['items'])->not->toBe($sent['properties']['data']['items']);
});

it('takes a page as the list it is documented as only where its keys were not kept', function (Closure $make, bool $list): void {
    $page = json_decode((string) Router::toResponse(request(), $make(collect(range(1, 6))->map(static fn (int $id): array => ['id' => $id, 'title' => 'Post '.$id])))->getContent());

    expect(is_array($page->data))->toBe($list)
        ->and(($this->accepts)(($this->published)(new ClassT(LengthAwarePaginator::class, [ScalarT::int(), $this->item])), $page))->toBe($list);
})->with([
    'forPage()' => [static fn (Collection $items) => new LengthAwarePaginator($items->forPage(2, 3), 6, 3, 2), false],
    'forPage()->values()' => [static fn (Collection $items) => new LengthAwarePaginator($items->forPage(2, 3)->values(), 6, 3, 2), true],
    'setCollection() of a filter()' => [static fn (Collection $items) => tap(new LengthAwarePaginator($items, 6, 6, 1), static fn ($page) => $page->setCollection($items->filter(static fn (array $item): bool => $item['id'] > 1))), false],
    'setCollection() of filter()->values()' => [static fn (Collection $items) => tap(new LengthAwarePaginator($items, 6, 6, 1), static fn ($page) => $page->setCollection($items->filter(static fn (array $item): bool => $item['id'] > 1)->values())), true],
]);

it('publishes the page wherever a paginator is sent', function () use ($authors): void {
    $page = ['$ref' => '#/components/schemas/AuthorDataPaginator'];
    $document = ($this->build)([
        'authors' => new ClassT(JsonResponse::class, [$authors(), new LiteralT(200)]),
        'labels' => new ClassT(JsonResponse::class, [new ArrayShapeT([new ArrayShapeField('authors', $authors())]), new LiteralT(200)]),
        'page' => new ClassT(AuthorPageData::class),
    ], [AuthorPageData::class => new ClassMetadata(AuthorPageData::class, [new PropertyMetadata('data', $authors())])]);

    expect(($this->body)($document, 'authors'))->toBe($page)
        ->and(($this->body)($document, 'labels')['properties']['authors'])->toBe($page)
        ->and(json_encode($document['components']['schemas']['AuthorPageData']['properties']['data']))->toContain('AuthorDataPaginator');
});

it('publishes a paginator returned from an action, through the real engine', function (string $method, string $paginator, array $members): void {
    ensureFixtureAvailable(FixtureRunner::available());
    static $analyses = null;
    $analyses ??= FixtureRunner::analyzeMany('app/Http/Controllers/BarePageController.php', 'App\\Http\\Controllers\\BarePageController', [
        'lengthAware', 'typed', 'documented', 'documentedByItem', 'contract', 'simple', 'simpleContract', 'countedContract',
        'cursor', 'cursorContract', 'encoded', 'nested', 'appended', 'mapped', 'ofData', 'ofResources', 'queried',
    ]);
    $type = ActionAnalysis::fromArray($analyses[$method])->returns[0]->type;
    if ($type instanceof ClassT && $type->fqcn === JsonResponse::class) {
        $type = $type->typeArgs[0];
    }
    if ($type instanceof ArrayShapeT) {
        expect(($this->published)($type)['properties']['users']['properties'])->toHaveKeys(['data', 'total']);
        $type = $type->fields[0]->type;
    }

    expect($type)->toBeInstanceOf(ClassT::class);
    $schema = ($this->published)($type);
    // Every form is the page of its own kind, with the item the analyser found for it.
    expect(array_diff_key($schema['properties'], ['data' => true]))->toBe(array_diff_key(($this->published)(new ClassT($paginator))['properties'], ['data' => true]))
        ->and($type->typeArgs[1]->toArray())->toMatchArray($members);
})->with(static function (): array {
    $user = ['kind' => 'class', 'fqcn' => 'App\\Models\\User'];

    return [
        'untyped' => ['lengthAware', LengthAwarePaginator::class, $user],
        'typed by class' => ['typed', LengthAwarePaginator::class, $user],
        'with a docblock' => ['documented', LengthAwarePaginator::class, $user],
        'with a docblock naming the item alone' => ['documentedByItem', LengthAwarePaginator::class, $user],
        'typed by contract' => ['contract', LengthAwarePaginator::class, $user],
        'simple' => ['simple', Paginator::class, $user],
        'simple by contract' => ['simpleContract', Paginator::class, $user],
        'counted under the wider contract' => ['countedContract', LengthAwarePaginator::class, $user],
        'cursor' => ['cursor', CursorPaginator::class, $user],
        'cursor by contract' => ['cursorContract', CursorPaginator::class, $user],
        'inside response()->json()' => ['encoded', LengthAwarePaginator::class, $user],
        'beside other members' => ['nested', LengthAwarePaginator::class, $user],
        'withQueryString()' => ['appended', LengthAwarePaginator::class, $user],
        'through() to an array' => ['mapped', LengthAwarePaginator::class, ['kind' => 'arrayShape']],
        'through() to Data' => ['ofData', LengthAwarePaginator::class, ['kind' => 'class', 'fqcn' => 'App\\Data\\AuthorData']],
        'through() to a resource' => ['ofResources', LengthAwarePaginator::class, ['kind' => 'class', 'fqcn' => 'App\\Http\\Resources\\UserResource']],
        'Query Builder' => ['queried', LengthAwarePaginator::class, $user],
    ];
})->group('fixture');
