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
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Inference\PhpStan\Analysis\ReturnedWrap;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;
use Docuccino\Inference\PhpStan\Tests\Support\RealScope;
use Docuccino\Inference\PhpStan\Translation\TypeTranslator;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AuthorData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\BylineData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\CreditedData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\RequestOnlyProbeData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\SignInData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use Spatie\LaravelData\Concerns\AppendableData;
use Spatie\LaravelData\CursorPaginatedDataCollection;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\PaginatedDataCollection;
use Spatie\LaravelData\Support\Partials\PartialsCollection;
use Spatie\LaravelData\Support\Wrapping\Wrap;

/*
 * `->wrap('x')` and `->withoutWrapping()` written on the object an action returns. laravel-data puts them
 * ahead of `defaultWrap()` and the global `data.wrap`, so the published envelope is checked against the
 * body laravel-data itself sends for each.
 */

/** @var Closure(string, ?string, list<DType>): ClassT $written what the engine hands over for a written wrap; null for `withoutWrapping()` */
$written = static fn (string $class, ?string $key, array $arguments = []): ClassT => new ClassT($class, [
    ...$arguments,
    new ClassT(Wrap::class, [$key === null ? new NullT : new LiteralT($key)]),
]);

$authors = [AuthorData::class => new ClassMetadata(AuthorData::class, [
    new PropertyMetadata('name', ScalarT::string()),
    new PropertyMetadata('email', ScalarT::string()),
])];

/** @var Closure(DType): array<string, mixed> $published the response schema of an action returning `$type` */
$published = static function (DType $type) use ($authors): array {
    $result = selfUnwrappedPageBuild($authors, [new ReturnSite($type, new SourceLocation(''))]);
    expect(diagnosticsCoded($result->diagnostics, 'spatie-data.root-wrap-unsettled'))->toBe([]);

    $document = $result->document->toArray();

    return resolveSchema($document, $document['paths']['/api/zz-pages']['get']['responses']['200']['content']['application/json']['schema']);
};

$author = static fn (): AuthorData => new AuthorData('a', 'a@example.com');

it('publishes the envelope laravel-data sends for the wrap written on the returned object', function (?string $global, Closure $returned, ClassT $type) use ($published): void {
    bootLaravelData($global);

    $wire = $returned()->toResponse(request())->getData(true);
    $schema = $published($type);

    if (array_is_list($wire)) {
        expect($schema['type'])->toBe('array');

        return;
    }

    expect(array_keys($schema['properties']))->toEqualCanonicalizing(array_keys($wire));
})->with([
    'an object, no wrap written' => ['data', static fn (): AuthorData => $author(), new ClassT(AuthorData::class)],
    'an object, withoutWrapping()' => ['data', static fn (): AuthorData => $author()->withoutWrapping(), $written(AuthorData::class, null)],
    'an object, wrap()' => ['data', static fn (): AuthorData => $author()->wrap('author'), $written(AuthorData::class, 'author')],
    'an object, wrap() with no global' => [null, static fn (): AuthorData => $author()->wrap('author'), $written(AuthorData::class, 'author')],
    'a collection, withoutWrapping()' => ['data', fn () => (new DataCollection(AuthorData::class, [$author()]))->withoutWrapping(), $written(DataCollection::class, null, [new ClassT(AuthorData::class)])],
    'a collection, wrap()' => ['data', fn () => (new DataCollection(AuthorData::class, [$author()]))->wrap('authors'), $written(DataCollection::class, 'authors', [new ClassT(AuthorData::class)])],
    'a page, wrap()' => ['data', fn () => (new PaginatedDataCollection(AuthorData::class, new LengthAwarePaginator([$author()], 1, 15)))->wrap('authors'), $written(PaginatedDataCollection::class, 'authors', [new ClassT(AuthorData::class)])],
    'a cursor page, wrap()' => ['data', fn () => (new CursorPaginatedDataCollection(AuthorData::class, new CursorPaginator([$author()], 15)))->wrap('authors'), $written(CursorPaginatedDataCollection::class, 'authors', [new ClassT(AuthorData::class)])],
]);

it('keeps the items of a page put under a key of its own typed as the data class', function () use ($published, $written): void {
    bootLaravelData('data');

    $schema = $published($written(PaginatedDataCollection::class, 'authors', [new ClassT(AuthorData::class)]));

    expect($schema['properties']['authors']['items']['$ref'])->toBe('#/components/schemas/AuthorData');
});

it('publishes both bodies of an action that wraps on one path only', function () use ($authors, $written): void {
    bootLaravelData('data');

    $document = selfUnwrappedPageBuild($authors, [new ReturnSite(
        UnionT::of([$written(AuthorData::class, null), new ClassT(AuthorData::class)]),
        new SourceLocation(''),
    )])->document->toArray();
    $schema = $document['paths']['/api/zz-pages']['get']['responses']['200']['content']['application/json']['schema'];

    $keys = array_map(static fn (array $branch): array => array_keys(resolveSchema($document, $branch)['properties']), $schema['anyOf'] ?? $schema['oneOf'] ?? []);
    expect($keys)->toEqualCanonicalizing([['name', 'email'], ['data']]);
});

it('publishes what additional() puts beside the object, wrapped or not', function (?string $global, array $added, array $expected) use ($authors, $author): void {
    bootLaravelData($global);
    $fields = array_map(static fn (string $key): ArrayShapeField => new ArrayShapeField($key, $added[$key] instanceof Closure ? new ClassT(Closure::class) : ScalarT::int()), array_keys($added));
    $type = new ClassT(AuthorData::class, [new ClassT(AppendableData::class, [new ArrayShapeT($fields)])]);

    $wire = $author()->additional($added)->toResponse(request())->getData(true);
    $document = selfUnwrappedPageBuild($authors, [new ReturnSite($type, new SourceLocation(''))])->document->toArray();
    $schema = $document['paths']['/api/zz-pages']['get']['responses']['200']['content']['application/json']['schema'];
    $keys = array_merge(...array_map(static fn (array $part): array => array_keys(resolveSchema($document, $part)['properties']), $schema['allOf'] ?? [$schema]));

    expect($keys)->toBe($expected);
    expect(array_diff($keys, array_keys($wire)))->toBe([]);
})->with([
    'no wrap' => [null, ['articles' => 3], ['name', 'email', 'articles']],
    'beside the wrap, not in it' => ['data', ['articles' => 3], ['data', 'articles']],
    'a value from a closure' => [null, ['articles' => static fn (): int => 3], ['name', 'email', 'articles']],
    // The class says that its name is a string, and here it is not.
    'in place of a member' => [null, ['name' => 3], ['name']],
    'in place of the wrap' => ['data', ['data' => 3], ['data']],
]);

it('publishes what two additional() calls send, whichever way the condition goes', function (string $returned, array $values, array $required) use ($authors): void {
    bootLaravelData(null);
    $send = eval('return static fn (\\'.AuthorData::class.' $author, bool $flag) => '.$returned.';');
    // The engine's own reading of the expression that is sent.
    [$type] = RealScope::returned(
        'function row(\\'.AuthorData::class.' $author, bool $flag) { return '.$returned.'; }',
        static fn (Node\Expr $expr, Scope $scope): ClassT => ReturnedWrap::sentAs(new ClassT(AuthorData::class), $expr, $scope, static fn (string $file): bool => true, (new TypeTranslator)->translate(...)),
    );

    $document = selfUnwrappedPageBuild($authors, [new ReturnSite($type, new SourceLocation(''))])->document->toArray();
    $schema = $document['paths']['/api/zz-pages']['get']['responses']['200']['content']['application/json']['schema'];
    $added = $schema['allOf'][1] ?? $schema;
    // Null for a member documented with any value.
    $documented = array_map(static fn (array $property): ?array => $property === [] ? null : array_column($property['anyOf'] ?? [$property], 'const'), $added['properties']);
    expect($documented)->toBe($values)->and($added['required'] ?? [])->toBe($required);

    foreach ([true, false] as $flag) {
        // Given a member before, where nothing reads it.
        $wire = $send((new AuthorData('a', 'a@example.com'))->additional(['m' => 1]), $flag)->toResponse(request())->getData(true);
        $given = array_intersect_key($wire, $values);
        expect(array_diff($required, array_keys($wire)))->toBe([])
            ->and(array_keys($given))->toBe(array_keys(array_intersect_key($values, $wire)));
        foreach ($given as $key => $value) {
            expect($values[$key] === null || in_array($value, $values[$key], true))->toBeTrue();
        }
    }
})->with([
    'members in the order written' => ['$author->additional(["b" => 1, "a" => 2])', ['b' => [1], 'a' => [2]], ['b', 'a']],
    'given again on one path' => ['$author->additional(["a" => 1])->additional($flag ? ["a" => 2] : [])', ['a' => [1, 2]], ['a']],
    'given on one path only' => ['$author->additional(["a" => 1])->additional($flag ? ["b" => 2] : [])', ['a' => [1], 'b' => null], ['a']],
    // The one given before is sent on the other.
    'given before, and again on one path' => ['$author->additional($flag ? ["m" => "x"] : [])', ['m' => null], []],
    'members with numbers' => ['$author->additional([5 => "x", "a" => 2])->additional([1])', ['a' => [2]], ['a']],
    // Its own value is sent on the other.
    'a member of the class, on one path' => ['$author->additional($flag ? ["name" => 2] : [])', ['name' => null], []],
    'a closure on one path' => ['$author->additional(["a" => 1])->additional($flag ? ["a" => fn (): int => 2] : [])', ['a' => null], ['a']],
]);

it('requires no member that only() or except() may leave out', function (Closure $sent, ClassT $type) use ($authors): void {
    bootLaravelData(null);
    $document = selfUnwrappedPageBuild($authors, [new ReturnSite($type, new SourceLocation(''))])->document->toArray();
    $schema = resolveSchema($document, $document['paths']['/api/zz-pages']['get']['responses']['200']['content']['application/json']['schema']);

    $wire = $sent()->toResponse(request())->getData(true);
    [$wire, $schema] = isset($wire['data']) ? [$wire['data'], $schema['properties']['data']] : [$wire, $schema];
    [$wire, $schema] = array_is_list($wire) ? [$wire[0], resolveSchema($document, $schema['items'])] : [$wire, $schema];

    expect(array_keys($wire))->toBe(['name'])
        ->and(array_keys($schema['properties']))->toBe(['name', 'email'])
        ->and($schema)->not->toHaveKey('required');
})->with([
    'an object' => [static fn () => $author()->only('name'), new ClassT(AuthorData::class, [new ClassT(PartialsCollection::class)])],
    'a collection' => [static fn () => (new DataCollection(AuthorData::class, [$author()]))->except('email'), new ClassT(DataCollection::class, [new ClassT(AuthorData::class), new ClassT(PartialsCollection::class)])],
    'a page' => [
        static fn () => (new PaginatedDataCollection(AuthorData::class, new LengthAwarePaginator([$author()], 1, 15)))->only('name'),
        new ClassT(PaginatedDataCollection::class, [new ClassT(AuthorData::class), new ClassT(PartialsCollection::class)]),
    ],
]);

it('publishes the object as it is where what only() or except() leaves out was not in it', function (string $calls, Closure $sent, bool $whole): void {
    bootLaravelData(null);
    // The calls as the engine reads them, so that the names go all the way from the source to the document.
    $type = RealScope::returned(
        'function row(\\'.SignInData::class.' $data, string $any) { $name = "code"; return $data'.$calls.'; }',
        static fn (Node\Expr $expr, Scope $scope): ClassT => ReturnedWrap::sentAs(new ClassT(SignInData::class), $expr, $scope, static fn (string $file) => null, (new TypeTranslator)->translate(...)),
    )[0];
    $classes = [
        AuthorData::class => new ClassMetadata(AuthorData::class, [new PropertyMetadata('name', ScalarT::string()), new PropertyMetadata('email', ScalarT::string())]),
        SignInData::class => new ClassMetadata(SignInData::class, [new PropertyMetadata('email', ScalarT::string()), new PropertyMetadata('author', new ClassT(AuthorData::class)), new PropertyMetadata('code', ScalarT::string())]),
    ];
    $document = selfUnwrappedPageBuild($classes, [new ReturnSite($type, new SourceLocation(''))])->document->toArray();
    $schema = $document['paths']['/api/zz-pages']['get']['responses']['200']['content']['application/json']['schema'];
    $wire = $sent(new SignInData('e', new AuthorData('a', 'a@example.com'), 'c'))->toResponse(request())->getData(true);

    expect($schema['$ref'])->toBe('#/components/schemas/'.($whole ? 'SignInData' : 'SignInDataSparse'))
        ->and(resolveSchema($document, $schema)['required'] ?? [])->toBe($whole ? ['email', 'author'] : [])
        // Whole means that every member is sent, those of the object below included.
        ->and(isset($wire['email'], $wire['author']['name'], $wire['author']['email']))->toBe($whole);
})->with([
    'except() a hidden member' => ['->except("code")', static fn (SignInData $data) => $data->except('code'), true],
    'except() a published one' => ['->except("email")', static fn (SignInData $data) => $data->except('email'), false],
    'except() both' => ['->except("code", "email")', static fn (SignInData $data) => $data->except('code', 'email'), false],
    'both, between braces' => ['->except("{code, email}")', static fn (SignInData $data) => $data->except('{code, email}'), false],
    'chained, a hidden one twice' => ['->except("code")->exceptWhen("code", true)', static fn (SignInData $data) => $data->except('code')->exceptWhen('code', true), true],
    'chained, a published one first' => ['->except("email")->except("code")', static fn (SignInData $data) => $data->except('email')->except('code'), false],
    'except() a member below' => ['->except("author.email")', static fn (SignInData $data) => $data->except('author.email'), false],
    'except() all' => ['->except("*")', static fn (SignInData $data) => $data->except('*'), false],
    'except() all below' => ['->except("author.*")', static fn (SignInData $data) => $data->except('author.*'), false],
    'a name in a variable' => ['->except($name)', static fn (SignInData $data) => $data->except('code'), true],
    'a name nobody can read' => ['->except($any)', static fn (SignInData $data) => $data->except('author'), false],
    'only() every published member' => ['->only("email", "author")', static fn (SignInData $data) => $data->only('email', 'author'), true],
    'every one, over two calls' => ['->only("email")->only("author")', static fn (SignInData $data) => $data->only('email')->only('author'), true],
    'only() some' => ['->only("email", "code")', static fn (SignInData $data) => $data->only('email', 'code'), false],
    'only() a member below' => ['->only("email", "author.name")', static fn (SignInData $data) => $data->only('email', 'author.name'), false],
    'only() all' => ['->only("*")', static fn (SignInData $data) => $data->only('*'), true],
    'every one, then less' => ['->only("email", "author")->except("author")', static fn (SignInData $data) => $data->only('email', 'author')->except('author'), false],
]);

it('requires no member a request may leave out, whatever the action writes', function (): void {
    bootLaravelData(null);
    $class = RequestOnlyProbeData::class;
    $type = new ClassT($class, [new ClassT(PartialsCollection::class, [new ArrayShapeT([new ArrayShapeField('except', new LiteralT('code'))])])]);
    $document = selfUnwrappedPageBuild([$class => new ClassMetadata($class, [new PropertyMetadata('name', ScalarT::string())])], [new ReturnSite($type, new SourceLocation(''))])->document->toArray();

    expect($document['paths']['/api/zz-pages']['get']['responses']['200']['content']['application/json']['schema']['$ref'])->toBe('#/components/schemas/RequestOnlyProbeDataSparse');
});

it('keeps the page of a class where nothing published is left out of its items', function (string $name, bool $shared) use ($authors): void {
    bootLaravelData(null);
    $partials = new ClassT(PartialsCollection::class, [new ArrayShapeT([new ArrayShapeField('except', new LiteralT($name))])]);
    $document = selfUnwrappedPageBuild($authors, [new ReturnSite(new ClassT(PaginatedDataCollection::class, [new ClassT(AuthorData::class), $partials]), new SourceLocation(''))])->document->toArray();

    expect(array_key_exists('AuthorDataSparse', $document['components']['schemas']))->toBe(! $shared)
        ->and(isset($document['paths']['/api/zz-pages']['get']['responses']['200']['content']['application/json']['schema']['$ref']))->toBe($shared);
})->with(['one it has not' => ['code', true], 'one it has' => ['email', false]]);

it('keeps the members of the class required where nothing leaves them out', function () use ($authors): void {
    bootLaravelData(null);
    $build = static fn (ClassT ...$types): array => selfUnwrappedPageBuild($authors, array_map(static fn (ClassT $type): ReturnSite => new ReturnSite($type, new SourceLocation('')), $types))->document->toArray()['components']['schemas'];
    $partial = new ClassT(AuthorData::class, [new ClassT(PartialsCollection::class)]);
    $both = $build(new ClassT(AuthorData::class), $partial);

    expect($both['AuthorData']['required'])->toBe(['name', 'email'])
        ->and($both['AuthorDataSparse'])->not->toHaveKey('required')
        // The one doesn't take its name from whether the other is published.
        ->and(array_keys($build($partial)))->toContain('AuthorDataSparse')->not->toContain('AuthorData');
});

it('requires no member of an object below the one that leaves some out', function (string $class, Closure $sent, bool $written, string $query, string $below = AuthorData::class): void {
    bootLaravelData(null);
    $type = new ClassT($class, $written ? [new ClassT(PartialsCollection::class)] : []);
    $classes = [$below => new ClassMetadata($below, [new PropertyMetadata('name', ScalarT::string()), new PropertyMetadata('email', ScalarT::string())]), $class => new ClassMetadata($class, [new PropertyMetadata('title', ScalarT::string()), new PropertyMetadata('author', new ClassT($below))])];
    $document = selfUnwrappedPageBuild($classes, [new ReturnSite($type, new SourceLocation(''))])->document->toArray();
    $schema = resolveSchema($document, $document['paths']['/api/zz-pages']['get']['responses']['200']['content']['application/json']['schema']);

    $wire = $sent(new $class('t', new $below('a', 'a@example.com')))->toResponse(Request::create('/?'.$query))->getData(true);

    expect(array_keys($wire['author']))->toBe(['name'])
        ->and($schema)->not->toHaveKey('required')
        ->and($schema['properties']['author']['$ref'])->toBe('#/components/schemas/'.class_basename($below).'Sparse')
        ->and($document['components']['schemas'][class_basename($below).'Sparse'])->not->toHaveKey('required');
})->with([
    'only()' => [BylineData::class, static fn (BylineData $data) => $data->only('author.name'), true, ''],
    'except()' => [BylineData::class, static fn (BylineData $data) => $data->except('author.email'), true, ''],
    'a request' => [CreditedData::class, static fn (CreditedData $data) => $data, false, 'only=author.name', RequestOnlyProbeData::class],
]);

it('requires no member a request may have left out', function (string $class, bool $required): void {
    bootLaravelData(null);
    $classes = [$class => new ClassMetadata($class, [new PropertyMetadata('name', ScalarT::string())])];
    $document = selfUnwrappedPageBuild($classes, [new ReturnSite(new ClassT($class), new SourceLocation(''))])->document->toArray();
    $schema = resolveSchema($document, $document['paths']['/api/zz-pages']['get']['responses']['200']['content']['application/json']['schema']);

    expect(isset($schema['required']))->toBe($required);
})->with([
    'by only' => [RequestOnlyProbeData::class, false],
    'by neither' => [AuthorData::class, true],
]);

it('recovers the members an action adds from its source', function (): void {
    ensureFixtureAvailable(FixtureRunner::available());

    $analyses = FixtureRunner::analyzeMany(
        'app/Http/Controllers/WrittenWrapController.php',
        'App\\Http\\Controllers\\WrittenWrapController',
        ['withMembers', 'withMembersOnOnePath'],
    );
    $type = ActionAnalysis::fromArray($analyses['withMembers'])->returns[0]->type;

    expect(array_map(static fn (DType $argument): string => $argument->fqcn, $type->typeArgs))->toBe([AppendableData::class, Wrap::class]);
    $fields = $type->typeArgs[0]->typeArgs[0]->fields;
    expect(array_column($fields, 'key'))->toBe(['articles', 'role', 'editors'])
        // The later call has the name.
        ->and(array_column($fields, 'type', 'key')['role'])->toEqual(new LiteralT('editor'))
        ->and(json_encode(array_column($fields, 'type', 'key')['editors']))->toContain('AuthorData');

    expect(ActionAnalysis::fromArray($analyses['withMembersOnOnePath'])->returns[0]->type->typeArgs[0]->typeArgs[0]->fields)->toEqual([
        new ArrayShapeField('role', UnionT::of([new LiteralT('author'), new LiteralT('editor')])),
        new ArrayShapeField('articles', new LiteralT(3)),
        new ArrayShapeField('desk', new LiteralT('news'), true),
    ]);
})->group('fixture');

it('recovers the wrap an action writes from its source', function (string $method, array $expected): void {
    ensureFixtureAvailable(FixtureRunner::available());
    if ($method === 'accepted' && ! str_contains((string) file_get_contents(FixtureRunner::path('vendor/spatie/laravel-data/src/Concerns/ResponsableData.php')), 'function withResponseStatus(')) {
        test()->markTestSkipped('laravel-data has withResponseStatus() from 4.24.');
    }

    $returns = ActionAnalysis::fromArray(FixtureRunner::analyzeMany(
        'app/Http/Controllers/WrittenWrapController.php',
        'App\\Http\\Controllers\\WrittenWrapController',
        [$method],
    )[$method])->returns;

    expect($returns)->toHaveCount(1);
    // A status written beside the wrap puts the object in the response that carries it.
    $type = $returns[0]->type->fqcn === JsonResponse::class ? $returns[0]->type->typeArgs[0] : $returns[0]->type;
    $last = $type->typeArgs === [] ? null : $type->typeArgs[array_key_last($type->typeArgs)];
    $key = $last instanceof ClassT && $last->fqcn === Wrap::class ? $last->typeArgs[0] : null;

    expect([$type->fqcn, $key instanceof LiteralT ? $key->value : ($key instanceof NullT ? 'none' : 'unsaid')])->toBe($expected);
})->with([
    'withoutWrapping()' => ['bare', ['App\\Data\\AuthorData', 'none']],
    'wrap()' => ['keyed', ['App\\Data\\AuthorData', 'author']],
    'a constant of another class' => ['namedKey', ['App\\Data\\AuthorData', 'author']],
    'the last call wins' => ['rewrapped', ['App\\Data\\AuthorData', 'author']],
    'a partial after it' => ['partial', ['App\\Data\\AuthorData', 'author']],
    'a status after it' => ['accepted', ['App\\Data\\AuthorData', 'author']],
    'a collection' => ['collection', ['Spatie\\LaravelData\\DataCollection', 'authors']],
    // What cannot be told from the returned expression alone claims no envelope, never one of several.
    'one of two keys' => ['chosen', ['App\\Data\\AuthorData', 'unsaid']],
    'a key or none' => ['sometimes', ['App\\Data\\AuthorData', 'unsaid']],
    'assigned on two paths and returned' => ['assigned', ['App\\Data\\AuthorData', 'unsaid']],
    'a key only a request decides' => ['computed', ['App\\Data\\AuthorData', 'unsaid']],
])->group('fixture');

it('rebuilds the action when the constant its key is written in changes', function (): void {
    ensureFixtureAvailable(FixtureRunner::available());

    // The key is published from a file the action only names, so a warm build must not outlive an edit there.
    $dependencies = ActionAnalysis::fromArray(FixtureRunner::analyzeMany(
        'app/Http/Controllers/WrittenWrapController.php',
        'App\\Http\\Controllers\\WrittenWrapController',
        ['namedKey'],
    )['namedKey'])->dependencyFiles;

    expect(fragmentAcrossDependencyEdit($dependencies, 'app/Support/EnvelopeKeys.php'))->toBe(['warm' => true, 'staleAfterEdit' => true]);
})->group('fixture');

it('recovers from its source that an action leaves members out', function (): void {
    ensureFixtureAvailable(FixtureRunner::available());

    $type = ActionAnalysis::fromArray(FixtureRunner::analyzeMany(
        'app/Http/Controllers/WrittenWrapController.php',
        'App\\Http\\Controllers\\WrittenWrapController',
        ['withFewerMembers'],
    )['withFewerMembers'])->returns[0]->type;

    expect(array_map(static fn (DType $argument): string => $argument->fqcn, $type->typeArgs))->toBe([PartialsCollection::class, Wrap::class]);
})->group('fixture');
