<?php

declare(strict_types=1);

use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\ThrowConfidence;
use Docuccino\Core\Inference\ThrowDisposition;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Tests\Fixtures\DeclaredErrors\HttpConflictException;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Routing\Router;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Workbench\App\Exceptions\PaymentRequiredException;
use Workbench\App\Http\Controllers\RefusalBesideAnswerController;

/**
 * An action that returns a response at a status and throws at the same one sends either body, so both are
 * documented. Each row is held to what Laravel answers.
 *
 * @return array<string, array{int, string, string|int|true, class-string}> action → status, the returned member and its value, the class thrown
 */
function refusalsBesideAnswers(): array
{
    return [
        'aborted' => [404, 'gone', true, HttpException::class],
        'thrown' => [404, 'gone', true, NotFoundHttpException::class],
        'missingModel' => [404, 'gone', true, ModelNotFoundException::class],
        'rendered' => [402, 'balance', 0, PaymentRequiredException::class],
        'sameShape' => [404, 'message', 'Archived', NotFoundHttpException::class],
    ];
}

/** @return callable(): TypeEngine */
function refusalBesideAnswerEngine(): callable
{
    $analyses = [];
    foreach (refusalsBesideAnswers() as $action => [$status, $member, $value, $class]) {
        $analyses[RefusalBesideAnswerController::class.'::'.$action] = new ActionAnalysis(
            returns: [new ReturnSite(new ClassT('Illuminate\\Http\\JsonResponse', [
                new ArrayShapeT([new ArrayShapeField($member, new LiteralT($value))]),
                new LiteralT($status),
            ]), new SourceLocation(''))],
            throws: [new ThrownException($class, $status, [], ThrowConfidence::Certain, ThrowDisposition::Signal)],
        );
    }

    return static fn (): TypeEngine => WorkbenchEngine::make(analysisOverrides: $analyses);
}

function refusalBesideAnswerRoutes(): callable
{
    return static function (Router $router): void {
        foreach (array_keys(refusalsBesideAnswers()) as $action) {
            $router->get('api/refused/'.$action, [RefusalBesideAnswerController::class, $action]);
        }
    };
}

it('publishes the body returned and the body thrown at one status, byte-identically', function (): void {
    $warm = assertWarmEqualsCold(refusalBesideAnswerRoutes(), refusalBesideAnswerRoutes(), refusalBesideAnswerEngine());

    assertGolden('workbench-refusal-beside-answer.uir.json', (new UirEmitter)->emit($warm->document));
});

it('documents every body the server sends', function (string $action): void {
    config()->set('app.debug', false);
    refusalBesideAnswerRoutes()(app('router'));
    [$status, $member, $value] = refusalsBesideAnswers()[$action];

    // Laravel sends one body or the other as the request asks.
    $returned = $this->getJson('api/refused/'.$action)->assertStatus($status)->assertExactJson([$member => $value]);
    $thrown = $this->getJson('api/refused/'.$action.'?refuse=1')->assertStatus($status);

    app()->instance(TypeEngine::class, refusalBesideAnswerEngine()());
    $document = generateDocument()->document->toArray();
    $response = resolveResponse($document, $document['paths']['/api/refused/'.$action]['get']['responses'][$status]);

    expect(membersSent($document, $response))->toContain(sentMembers($returned), sentMembers($thrown));
})->with(array_keys(refusalsBesideAnswers()));

/**
 * What one route publishes, its references followed.
 *
 * @param  list<ThrownException>  $throws
 * @return array{string, array<string, mixed>, array<string, mixed>} the document's bytes, the document, and the response at the status
 */
function besideAnswer(string $action, ClassT $returned, array $throws, string $status, string ...$middleware): array
{
    app('router')->get('api/beside', [RefusalBesideAnswerController::class, $action])->middleware($middleware);
    app()->instance(TypeEngine::class, WorkbenchEngine::make(analysisOverrides: [
        RefusalBesideAnswerController::class.'::'.$action => new ActionAnalysis(returns: [new ReturnSite($returned, new SourceLocation(''))], throws: $throws),
    ]));
    $document = generateDocument()->document;
    $emitted = $document->toArray();

    return [(new UirEmitter)->emit($document), $emitted, resolveResponse($emitted, $emitted['paths']['/api/beside']['get']['responses'][$status])];
}

/** @return list<list<string>> the members of each body a response may have, in order */
function membersSent(array $document, array $response): array
{
    $schema = resolveSchema($document, $response['content']['application/json']['schema']);
    $members = array_map(static function (array $body) use ($document): array {
        $names = array_keys(resolveSchema($document, $body)['properties']);
        sort($names);

        return $names;
    }, $schema['anyOf'] ?? [$schema]);
    sort($members);

    return $members;
}

/** @return list<string> */
function sentMembers(TestResponse $response): array
{
    $names = array_keys($response->json());
    sort($names);

    return $names;
}

function returnedAt(int $status, string $member, string|bool $value): ClassT
{
    return new ClassT('Illuminate\\Http\\JsonResponse', [new ArrayShapeT([new ArrayShapeField($member, new LiteralT($value))]), new LiteralT($status)]);
}

function thrownAt(string $class, int $status): ThrownException
{
    return new ThrownException($class, $status, [], ThrowConfidence::Certain, ThrowDisposition::Signal);
}

it('publishes the same whichever error was read first', function (): void {
    config()->set('app.debug', false);
    refusalBesideAnswerRoutes()(app('router'));
    app('router')->get('api/refused/twoErrors', [RefusalBesideAnswerController::class, 'twoErrors']);
    // Three answers to three requests: two are a message, one the problem the exception renders.
    $sent = array_map(fn (string $query): array => sentMembers($this->getJson('api/refused/twoErrors?'.$query)->assertStatus(402)), ['', 'refuse=1', 'render=1']);
    expect($sent)->toBe([['message'], ['message'], ['status', 'title', 'type']]);

    $throws = [thrownAt(HttpException::class, 402), thrownAt(PaymentRequiredException::class, 402)];
    [$json, $document, $response] = besideAnswer('twoErrors', returnedAt(402, 'message', 'Unpaid'), $throws, '402');

    expect(membersSent($document, $response))->toBe([['message'], ['status', 'title', 'type']])
        ->and(besideAnswer('twoErrors', returnedAt(402, 'message', 'Unpaid'), array_reverse($throws), '402')[0])->toBe($json);
});

it('publishes the same whichever route comes first', function (): void {
    $reversed = static function (Router $router): void {
        foreach (array_reverse(array_keys(refusalsBesideAnswers())) as $action) {
            $router->get('api/refused/'.$action, [RefusalBesideAnswerController::class, $action]);
        }
    };
    $emit = static fn (callable $routes): array => localityBuild($routes, refusalBesideAnswerEngine())->document->toArray()['paths'];

    expect($emit($reversed))->toEqual($emit(refusalBesideAnswerRoutes()));
});

it('documents the body a throttled action returns at 429 itself', function (): void {
    app('router')->get('api/slow', [RefusalBesideAnswerController::class, 'throttled'])->middleware('throttle:1,1');
    $this->getJson('api/slow')->assertStatus(429)->assertExactJson(['gone' => true])->assertHeaderMissing('Retry-After');
    $refused = $this->getJson('api/slow')->assertStatus(429)->assertHeader('Retry-After');

    app('router')->get('api/other', [RefusalBesideAnswerController::class, 'sameShape'])->middleware('throttle:1,1');
    [, , $response] = besideAnswer('throttled', returnedAt(429, 'gone', true), [], '429', 'throttle:1,1');

    // Only the middleware's answer has the header, so a client may not count on it.
    expect($refused->json())->toHaveKey('message')
        ->and($response['content']['application/json']['schema']['anyOf'][1]['$ref'])->toBe('#/components/schemas/TooManyRequests')
        ->and($response['headers']['Retry-After'])->not->toHaveKey('required');
});

it('takes the headers of one answer as optional, and its name off the response, where the other has the same body', function (): void {
    [, , $response] = besideAnswer('throttled', returnedAt(429, 'message', 'Slow down'), [], '429', 'throttle:1,1');

    expect($response['x-docuccino']['facts'] ?? [])->not->toHaveKey('component')
        ->and($response['content']['application/json']['schema']['$ref'])->toBe('#/components/schemas/TooManyRequests')
        ->and($response['content']['application/json']['schema']['x-docuccino'])->toHaveKey('provenance')
        ->and($response['headers']['Retry-After'])->not->toHaveKey('required');
});

it('refers to the error an author named beside the body returned', function (): void {
    app('router')->get('api/plain', [RefusalBesideAnswerController::class, 'thrown']);
    app('router')->get('api/beside', [RefusalBesideAnswerController::class, 'aborted']);
    $analysis = static fn (array $returns): ActionAnalysis => new ActionAnalysis(returns: $returns, throws: [thrownAt(HttpConflictException::class, 409)]);
    app()->instance(TypeEngine::class, WorkbenchEngine::make(analysisOverrides: [
        RefusalBesideAnswerController::class.'::thrown' => $analysis([]),
        RefusalBesideAnswerController::class.'::aborted' => $analysis([new ReturnSite(returnedAt(409, 'gone', true), new SourceLocation(''))]),
    ]));
    $schema = generateDocument()->document->toArray()['paths']['/api/beside']['get']['responses'][409]['content']['application/json']['schema'];

    // A client that catches `ResourceMissing` on one operation catches it on the other.
    expect($schema['anyOf'][0]['properties'])->toHaveKey('gone')
        ->and($schema['anyOf'][1]['$ref'])->toBe('#/components/schemas/ResourceMissing');
});

it('says the same from the facts as from the build that stated them', function (): void {
    $build = static fn (): GenerationResult => localityBuild(refusalBesideAnswerRoutes(), refusalBesideAnswerEngine());
    [$json, $direct] = BundledBuild::collect(build: $build);

    expect($json)->toContain('"isThrown":true')
        ->and(BundledBuild::compiled($json))->toBe($direct);
});

it('says the same built in workers', function (): void {
    $build = static fn (): string => (new UirEmitter)->emit(localityBuild(refusalBesideAnswerRoutes(), refusalBesideAnswerEngine())->document);

    expect(inWorkers(3, $build)[0])->toBe($build());
});

it('keeps the shared error where what is returned is that error in the action’s own words', function (): void {
    refusalBesideAnswerRoutes()(app('router'));
    app()->instance(TypeEngine::class, refusalBesideAnswerEngine()());

    $document = generateDocument()->document->toArray();
    $answers = static fn (string $action): ?string => $document['paths']['/api/refused/'.$action]['get']['responses'][404]['$ref'] ?? null;

    // `{message: "Archived"}` is a `{message: string}`, so one name serves both. Two different bodies are no
    // one error: a `NotFound` that may lack its message would be a false type to catch.
    expect($answers('sameShape'))->toBe('#/components/responses/NotFound')
        ->and($answers('thrown'))->toBe('#/components/responses/Error404')
        ->and($document['components']['schemas']['NotFound']['required'])->toBe(['message']);
});
