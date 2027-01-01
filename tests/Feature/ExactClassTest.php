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
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Workbench\App\Http\Controllers\RefusalBesideAnswerController;

/**
 * An `HttpException` a renderer answers by `match ($e::class)`: 404 `{missing}` for the subclass, and otherwise
 * `{refused}` at `$ownStatus`.
 *
 * @param  bool  $isKnowing  whether the engine tells the two requests apart
 * @return array<string, list<list<string>>> status → the members of each body
 */
function answersByClass(bool $isExactClass, bool $isKnowing, int $ownStatus): array
{
    $symbol = registerRenderCallback(static fn (HttpException $e) => null, HttpException::class);
    $answer = static fn (string $member, int $status, int $line): ActionAnalysis => new ActionAnalysis(returns: [new ReturnSite(
        new ClassT('Illuminate\\Http\\JsonResponse', [new ArrayShapeT([new ArrayShapeField($member, new LiteralT(true))]), new LiteralT($status)]),
        new SourceLocation('', $line),
    )]);
    $throws = [new ThrownException(HttpException::class, null, [], ThrowConfidence::Certain, ThrowDisposition::Signal, isExactClass: $isExactClass)];

    app('router')->get('api/answered', [RefusalBesideAnswerController::class, 'thrown']);
    app()->instance(TypeEngine::class, WorkbenchEngine::make(
        [$symbol => $answer('missing', 404, 1), ...($isKnowing ? [$symbol.'#exactly' => $answer('refused', $ownStatus, 2)] : [])],
        analysisOverrides: [RefusalBesideAnswerController::class.'::thrown' => new ActionAnalysis(throws: $throws)],
    ));
    $document = generateDocument()->document->toArray();

    $answers = [];
    foreach ($document['paths']['/api/answered']['get']['responses'] as $status => $response) {
        $schema = resolveSchema($document, resolveResponse($document, $response)['content']['application/json']['schema'] ?? []);
        $answers[$status] = array_map(static fn (array $body): array => array_keys(resolveSchema($document, $body)['properties']), $schema['anyOf'] ?? [$schema]);
        sort($answers[$status]);
    }

    return $answers;
}

/** What an exception `$exceptions->map()` makes a `RuntimeException` of is answered with, by the same renderer. */
function answersToMapped(Closure|string $to, bool $isExactClass, string $thrown = DomainException::class, bool $mayReturnIt = false): array
{
    $renderer = registerRenderCallback(static fn (RuntimeException $e) => null, RuntimeException::class);
    $map = registerExceptionMap($thrown, $to, $thrown);
    $answer = static fn (int $status): ActionAnalysis => new ActionAnalysis(returns: [new ReturnSite(
        new ClassT('Illuminate\\Http\\JsonResponse', [new ArrayShapeT([new ArrayShapeField('message', new LiteralT('x'))]), new LiteralT($status)]),
        new SourceLocation(''),
    )]);
    $throw = static fn (string $class, bool $isExact): ActionAnalysis => new ActionAnalysis(throws: [new ThrownException($class, null, [], ThrowConfidence::Certain, ThrowDisposition::Signal, isExactClass: $isExact)]);

    app('router')->get('api/answered', [RefusalBesideAnswerController::class, 'thrown']);
    app()->instance(TypeEngine::class, WorkbenchEngine::make(
        [$renderer => $answer(404), $renderer.'#exactly' => $answer(500), ...($map === '' ? [] : [$map => new ActionAnalysis(
            returns: [new ReturnSite(new ClassT(RuntimeException::class), new SourceLocation(''), returnsParameter: $mayReturnIt ? 'e' : null)],
            throws: $throw(RuntimeException::class, $isExactClass)->throws,
        )])],
        analysisOverrides: [RefusalBesideAnswerController::class.'::thrown' => $throw($thrown, $mayReturnIt)],
    ));

    return array_keys(generateDocument()->document->toArray()['paths']['/api/answered']['get']['responses']);
}

it('documents the answer to the class a map makes, which is exact where the map builds it', function (): void {
    // Laravel maps to a class name with `new $to('', 0, $e)`, so no subclass is ever rendered.
    expect(answersToMapped(RuntimeException::class, false))->toBe([500]);
});

it('documents the answer to what a mapper returns as exactly as the mapper says it', function (bool $isExactClass, int $status): void {
    expect(answersToMapped(static fn (DomainException $e) => new RuntimeException, $isExactClass))->toBe([$status]);
})->with(['built there' => [true, 500], 'made elsewhere' => [false, 404]]);

it('takes a mapper that may make another of the class it is handed for one that may answer as a subclass', function (): void {
    // `fn (RuntimeException $e) => $e->getCode() === 1 ? $e : $errors->make()`, where `make()` may return a subclass.
    expect(answersToMapped(static fn (RuntimeException $e) => $e, false, RuntimeException::class, true))->toBe([404]);
});

it('says the same warm, in workers and from the facts', function (): void {
    $routes = static fn (Router $router) => $router->get('api/answered', [RefusalBesideAnswerController::class, 'thrown']);
    $answers = answersByClass(isExactClass: false, isKnowing: true, ownStatus: 404);
    $bound = app(TypeEngine::class);
    $build = static fn (): GenerationResult => localityBuild($routes, static fn (): TypeEngine => $bound);

    $cold = (new UirEmitter)->emit(assertWarmEqualsCold($routes, $routes, static fn (): TypeEngine => $bound)->document);

    expect($answers)->toBe([404 => [['missing'], ['refused']]])
        ->and(inWorkers(3, static fn (): string => (new UirEmitter)->emit($build()->document))[0])->toBe($cold);

    [$json, $direct] = BundledBuild::collect(build: $build);
    expect(BundledBuild::compiled($json))->toBe($direct);
});

it('documents the answer to a subclass and to the class itself where either may be thrown', function (): void {
    expect(answersByClass(isExactClass: false, isKnowing: true, ownStatus: 500))->toBe([404 => [['missing']], 500 => [['refused']]]);
});

it('documents both where they share a status', function (): void {
    expect(answersByClass(isExactClass: false, isKnowing: true, ownStatus: 404))->toBe([404 => [['missing'], ['refused']]]);
});

it('documents the one answer to a class known to be exact', function (): void {
    expect(answersByClass(isExactClass: true, isKnowing: true, ownStatus: 500))->toBe([500 => [['refused']]]);
});

it('documents what it always did for an engine and an extension that say nothing of exactness', function (): void {
    expect(answersByClass(isExactClass: false, isKnowing: false, ownStatus: 500))->toBe([404 => [['missing']]]);
});
