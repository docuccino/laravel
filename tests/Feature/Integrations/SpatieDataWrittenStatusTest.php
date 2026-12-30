<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\PayloadStatusT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AuthorData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Support\Wrapping\Wrap;

/*
 * `->withResponseStatus(202)` written on the object an action returns, which laravel-data has from 4.24 and
 * sends ahead of its own 201 for a POST and 200 for the rest.
 */

it('publishes the status and body laravel-data sends for a status written on the returned object', function (string $method, Closure $returned, ClassT $payload): void {
    if (! method_exists(AuthorData::class, 'withResponseStatus')) {
        test()->markTestSkipped('laravel-data has withResponseStatus() from 4.24.');
    }
    bootLaravelData('data');

    $sent = $returned(new AuthorData('a', 'a@example.com'))->toResponse(Request::create('/', $method));

    $document = selfUnwrappedPageBuild(
        [AuthorData::class => new ClassMetadata(AuthorData::class, [new PropertyMetadata('name', ScalarT::string()), new PropertyMetadata('email', ScalarT::string())])],
        [new ReturnSite(new ClassT(JsonResponse::class, [$payload, new LiteralT(202), new PayloadStatusT]), new SourceLocation(''))],
    )->document->toArray();
    $responses = $document['paths']['/api/zz-pages']['get']['responses'];
    $schema = resolveSchema($document, $responses[(string) $sent->getStatusCode()]['content']['application/json']['schema']);

    expect($responses)->not->toHaveKeys(['200'])
        ->and(array_keys($schema['properties']))->toBe(array_keys($sent->getData(true)));
})->with([
    'an object' => ['GET', static fn (AuthorData $author) => $author->withResponseStatus(202), new ClassT(AuthorData::class)],
    'an object, from a POST' => ['POST', static fn (AuthorData $author) => $author->withResponseStatus(202), new ClassT(AuthorData::class)],
    'an object with a wrap' => ['GET', static fn (AuthorData $author) => $author->wrap('author')->withResponseStatus(202), new ClassT(AuthorData::class, [new ClassT(Wrap::class, [new LiteralT('author')])])],
    'a collection' => ['GET', static fn (AuthorData $author) => (new DataCollection(AuthorData::class, [$author]))->withResponseStatus(202), new ClassT(DataCollection::class, [new ClassT(AuthorData::class)])],
]);

/** @var Closure(string): ActionAnalysis $analysed */
$analysed = static function (string $method): ActionAnalysis {
    ensureFixtureAvailable(FixtureRunner::available());
    if (! str_contains((string) file_get_contents(FixtureRunner::path('vendor/spatie/laravel-data/src/Concerns/ResponsableData.php')), 'function withResponseStatus(')) {
        test()->markTestSkipped('laravel-data has withResponseStatus() from 4.24.');
    }

    return ActionAnalysis::fromArray(FixtureRunner::analyzeMany(
        'app/Http/Controllers/WrittenStatusController.php',
        'App\\Http\\Controllers\\WrittenStatusController',
        [$method],
    )[$method]);
};

it('recovers the status an action writes from its source', function (string $method, string $payload, ?int $status) use ($analysed): void {
    $returns = $analysed($method)->returns;

    expect($returns)->toHaveCount(1);
    $type = $returns[0]->type;

    expect($type->fqcn === JsonResponse::class ? $type->typeArgs[2] ?? null : new PayloadStatusT)->toEqual(new PayloadStatusT);
    expect($type->fqcn === JsonResponse::class ? [$type->typeArgs[0]->fqcn, $type->typeArgs[1]->value] : [$type->fqcn, null])->toBe([$payload, $status]);
})->with([
    'a number' => ['literal', 'App\\Data\\AuthorData', 202],
    'a constant of another class' => ['constant', 'App\\Data\\AuthorData', 202],
    'the last call wins' => ['last', 'App\\Data\\AuthorData', 202],
    'a wrap and a partial after it' => ['beforeOthers', 'App\\Data\\AuthorData', 202],
    'a collection' => ['collection', DataCollection::class, 202],
    // Its `calculateResponseStatus()` answers 201 whatever is written.
    'a class deciding its own status' => ['overridden', 'App\\Data\\CreatedThingData', null],
    'a method of the application\'s own' => ['ownMethod', 'App\\Data\\TracedThingData', null],
    'another object returned after it' => ['replaced', 'App\\Data\\RenewedThingData', null],
    // What cannot be told from the returned expression alone claims no status.
    'a status only a request decides' => ['computed', 'App\\Data\\AuthorData', null],
    'one of two statuses' => ['oneOfTwo', 'App\\Data\\AuthorData', null],
    'written on one path' => ['onOnePath', 'App\\Data\\AuthorData', null],
])->group('fixture');

it('rebuilds the action when the constant its status is written in changes', function () use ($analysed): void {
    expect(fragmentAcrossDependencyEdit($analysed('constant')->dependencyFiles, 'app/Support/SentStatuses.php'))
        ->toBe(['warm' => true, 'staleAfterEdit' => true]);
})->group('fixture');
