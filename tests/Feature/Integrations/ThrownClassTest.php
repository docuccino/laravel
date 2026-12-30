<?php

declare(strict_types=1);

use App\Exceptions\ArmScopedRenderer;
use App\Http\Controllers\ThrownClassController;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The class an action's error is recorded as, held to the one Laravel hands a renderer when the action really
 * runs (`app/Http/Controllers/ThrownClassController.php`): a renderer choosing by class answers with one arm.
 */
beforeEach(function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
    require_once fixtureSourcePath('app/Exceptions/ArmScopedRenderer.php');
    require_once fixtureSourcePath('app/Exceptions/InvoiceProblem.php');
    require_once fixtureSourcePath('app/Http/Controllers/ThrownClassController.php');
    require_once fixtureSourcePath('app/Services/RefusalService.php');
});

it('reads the arm PHP takes for the error an action throws', function (string $action, string $class, string $renderer): void {
    $throws = ActionAnalysis::fromArray(FixtureRunner::analyze('app/Http/Controllers/ThrownClassController.php', ThrownClassController::class, $action))->throws;
    expect(array_map(static fn (ThrownException $throw): string => $throw->exceptionFqcn, $throws))->toBe([$class]);

    $returns = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable('app/Exceptions/ArmScopedRenderer.php', ArmScopedRenderer::class, $renderer, param: 'e', narrowType: $throws[0]->exceptionFqcn, exactly: $throws[0]->isExactClass))->returns;
    expect($returns)->toHaveCount(1);
    $response = $returns[0]->type;
    assert($response instanceof ClassT);

    [$status, $body] = $class === NotFoundHttpException::class ? [404, ['missing' => true]] : [500, ['status' => 500]];
    $handed = null;
    app(ExceptionHandler::class)->renderable(static function (Throwable $e) use ($renderer, &$handed) {
        $handed = $e::class;

        return (new ArmScopedRenderer)->{$renderer}($e);
    });
    Route::get('refused', [ThrownClassController::class, $action]);
    $this->get('refused')->assertStatus($status)->assertExactJson($body);

    $member = array_key_first($body);
    expect($handed)->toBe($class)
        ->and($response->typeArgs[1])->toEqual(new LiteralT($status))
        ->and(schemaConverter()->convert($response->typeArgs[0])['properties'])->toHaveKey($member.'.const', $body[$member]);
})->with([
    'abort()' => ['aborted', NotFoundHttpException::class],
    'abort_if()' => ['abortedIf', NotFoundHttpException::class],
    'abort_unless()' => ['abortedUnless', NotFoundHttpException::class],
    'abort() at a 404 in quotes' => ['quoted', NotFoundHttpException::class],
    'abort() at a 404 an enum gives' => ['reasoned', NotFoundHttpException::class],
    'abort() at another status' => ['forbidden', HttpException::class],
    'the base class at a 404' => ['base', HttpException::class],
    'a class above them all' => ['failed', RuntimeException::class],
])->with([
    'match on the class' => ['missing'],
    'match on instanceof' => ['missingTested'],
    'if on instanceof' => ['missingFirst'],
])->group('fixture');

it('documents a 404 with the renderer registered for the class abort() throws', function (): void {
    // Laravel matches a render callback by the class it is typed for, so this one answers `abort(404)`.
    $callback = static fn (NotFoundHttpException $e) => response()->json(['missing' => $e->getStatusCode()], 404);
    $symbol = registerRenderCallback($callback, NotFoundHttpException::class);
    Route::get('api/refused', [ThrownClassController::class, 'aborted']);

    app()->instance(TypeEngine::class, WorkbenchEngine::make(
        [$symbol => new ActionAnalysis(returns: [new ReturnSite(new ClassT('Illuminate\\Http\\JsonResponse', [
            new ArrayShapeT([new ArrayShapeField('missing', ScalarT::int())]),
            new LiteralT(404),
        ]), new SourceLocation(''))])],
        analysisOverrides: [ThrownClassController::class.'::aborted' => ActionAnalysis::fromArray(
            FixtureRunner::analyze('app/Http/Controllers/ThrownClassController.php', ThrownClassController::class, 'aborted'),
        )],
    ));

    $document = generateDocument()->document->toArray();
    $content = resolveResponse($document, $document['paths']['/api/refused']['get']['responses']['404'])['content'];
    $sent = $this->getJson('api/refused')->assertStatus(404)->json();

    expect(array_keys(resolveSchema($document, $content['application/json']['schema'])['properties']))->toBe(array_keys($sent));
})->group('fixture');

it('reads each error an abort() choosing between statuses throws', function (): void {
    $throws = ActionAnalysis::fromArray(FixtureRunner::analyze('app/Http/Controllers/ThrownClassController.php', ThrownClassController::class, 'chosen'))->throws;

    $sent = [];
    app(ExceptionHandler::class)->renderable(static function (HttpException $e) use (&$sent) {
        $sent[] = $e::class.'@'.$e->getStatusCode();
    });
    Route::match(['get', 'post'], 'refused', [ThrownClassController::class, 'chosen']);
    $this->postJson('refused')->assertStatus(403);
    $this->getJson('refused')->assertStatus(404);

    expect(array_map(static fn (ThrownException $throw): string => $throw->identityKey(), $throws))->toBe($sent);
})->group('fixture');

it('takes a 404 a catch for its class takes, and leaves the refusal it does not', function (): void {
    $throws = ActionAnalysis::fromArray(FixtureRunner::analyze('app/Http/Controllers/ThrownClassController.php', ThrownClassController::class, 'caught'))->throws;

    Route::match(['get', 'post'], 'refused', [ThrownClassController::class, 'caught']);
    $this->getJson('refused')->assertStatus(200)->assertExactJson(['missing' => true]);
    $this->postJson('refused')->assertStatus(403);

    expect(array_map(static fn (ThrownException $throw): string => $throw->identityKey(), $throws))->toBe([HttpException::class.'@403']);
})->group('fixture');

/**
 * What the document says an action answers with, beside what it answers with when each query is sent.
 *
 * @param  list<string>  $queries  each a query of a GET, or `POST`
 * @return array{array<string, list<string>>, array<string, list<string>>} status → the members of each body, documented and sent, and none where there is no body
 */
function refusalsDocumentedAndSent(string $action, string $renderer, array $queries): array
{
    $callback = static fn (Throwable $e) => (new ArmScopedRenderer)->{$renderer}($e);
    $symbol = registerRenderCallback($callback, Throwable::class);
    $read = static fn (string $class, bool $exactly): ActionAnalysis => ActionAnalysis::fromArray(
        FixtureRunner::analyzeCallable('app/Exceptions/ArmScopedRenderer.php', ArmScopedRenderer::class, $renderer, param: 'e', narrowType: $class, exactly: $exactly),
    );

    $analysis = ActionAnalysis::fromArray(FixtureRunner::analyze('app/Http/Controllers/ThrownClassController.php', ThrownClassController::class, $action));
    $callables = [];
    foreach ($analysis->throws as $throw) {
        $ref = str_replace(Throwable::class, $throw->exceptionFqcn, $symbol);
        $callables[$ref] = $read($throw->exceptionFqcn, false);
        $callables[$ref.'#exactly'] = $read($throw->exceptionFqcn, true);
    }

    Route::match(['get', 'post'], 'api/refused', [ThrownClassController::class, $action]);
    app()->instance(TypeEngine::class, WorkbenchEngine::make($callables, analysisOverrides: [ThrownClassController::class.'::'.$action => $analysis]));
    $document = generateDocument()->document->toArray();

    $documented = [];
    foreach ($document['paths']['/api/refused']['get']['responses'] as $status => $response) {
        $content = resolveResponse($document, $response)['content'] ?? [];
        $schema = resolveSchema($document, $content['application/json']['schema'] ?? []);
        $documented[$status] = [];
        foreach ($content === [] ? [] : ($schema['anyOf'] ?? [$schema]) as $body) {
            $documented[$status][] = implode(',', array_keys(resolveSchema($document, $body)['properties'] ?? []));
        }
    }

    $sent = [];
    foreach ($queries as $query) {
        $response = $query === 'POST' ? test()->postJson('api/refused') : test()->getJson('api/refused?'.$query);
        $body = $response->getContent() === '' ? [] : [implode(',', array_keys($response->json()))];
        $sent[$response->status()] = [...$sent[$response->status()] ?? [], ...$body];
    }

    return [$documented, $sent];
}

it('documents every answer an error of a class not known to be exact may have', function (string $action, array $queries, string $renderer): void {
    [$documented, $sent] = refusalsDocumentedAndSent($action, $renderer, $queries);

    // A request that says 404 is answered by the arm for the subclass, and any other by the default.
    [$missing, $refused] = $renderer === 'missing' ? [[404 => ['missing']], [500 => ['status']]] : [[400 => ['missing']], [400 => ['refused']]];
    expect($sent)->toBe(match (true) {
        count($queries) === 2 => $renderer === 'missing' ? $missing + $refused : [400 => ['missing', 'refused']],
        $action === 'forbidden' => $refused,
        default => $missing,
    });

    foreach ($sent as $status => $bodies) {
        expect($documented[$status] ?? [])->toContain(...$bodies);
    }
    // And no answer to a 404 where the class says there is none.
    expect($action === 'forbidden' ? $documented : [])->not->toHaveKey('404');
})->with([
    "abort('404')" => ['quoted', ['']],
    'abort($b ? 404 : 403)' => ['chosen', ['', 'POST']],
    'abort() at a status of the request' => ['requested', ['status=404', 'status=403']],
    'a service that declares the base class' => ['declared', ['status=404', 'status=403']],
    'an exception a service makes' => ['made', ['status=404', 'status=403']],
    'a helper handed the status' => ['handed', ['status=404', 'status=403']],
    'a helper whose docblock promises a 403' => ['promised', ['status=404', 'status=403']],
    'abort(403)' => ['forbidden', ['']],
])->with(['at a status each' => ['missing'], 'at one status' => ['missingAlike']])->group('fixture');

it('documents no body as one of any shape, which takes in the body of another answer at its status', function (string $action, array $queries, string $renderer, array $documented, array $sent): void {
    // Laravel sends `noContent(404)` with nothing in it, but one return of a renderer is read and others may send a body.
    expect(refusalsDocumentedAndSent($action, $renderer, $queries))->toBe([[404 => $documented], [404 => $sent]]);
})->with([
    'the subclass alone has one' => ['requested', ['status=404', 'status=403'], 'missingOrNothing', ['missing'], ['missing']],
    // Vaguer than the `{missing}` alone, and true whichever of the renderer's returns was not read.
    'the first of two statuses' => ['chosen', ['', 'POST'], 'missingOrNothing', [''], ['missing']],
    'the second of two statuses' => ['chosen', ['', 'POST'], 'nothingOrRefused', [''], ['refused']],
    'the first of two statuses, where the second has two answers' => ['chosen', ['', 'POST'], 'missingOrQuiet', [''], ['missing', 'refused']],
    'the error alone, beside a response returned' => ['emptied', ['', 'POST'], 'missing', ['missing'], ['missing']],
    // The arm for the subclass is one of any shape, since other arms may be unread, and the default is one of those.
    'the class itself alone has one' => ['requested', ['status=404', 'status=403'], 'nothingOrRefused', [''], ['refused']],
    'a default choosing between two' => ['requested', ['status=404', 'status=403'], 'nothingOrEither', [''], ['missing', 'refused']],
    'a default that is a match' => ['requested', ['status=404', 'status=403'], 'nothingOrMatched', [''], ['missing', 'refused']],
    'a default a helper chooses' => ['requested', ['status=404', 'status=403'], 'nothingOrMade', [''], ['missing', 'refused']],
    'a default a variable holds' => ['requested', ['status=404', 'status=403'], 'nothingOrHeld', [''], ['missing', 'refused']],
    // The first arm for a subclass is read, and it is not the one a 404 is answered by.
    'two arms for a subclass' => ['requested', ['status=404', 'status=403'], 'nothingOrMissing', [''], ['missing', 'refused']],
    // One return of a renderer is read, so what the others send is not known: a body of any shape.
    'a renderer with a second return' => ['forbidden', ['', 'POST'], 'nothingToPost', [''], ['refused']],
    'the same beside a response returned' => ['closed', ['', 'POST'], 'nothingToPost', [''], ['refused', 'closed']],
])->group('fixture');
