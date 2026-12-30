<?php

declare(strict_types=1);

use App\Exceptions\ArmScopedRenderer;
use Docuccino\Core\Contract\ContractIndex;
use Docuccino\Core\Contract\SchemaCheck;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\NullT;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A render callback answering with a `match` on the exception (`app/Exceptions/ArmScopedRenderer.php`): what
 * the real engine reads for a thrown class, held to what Laravel sends when it is thrown.
 */
it('reads the arm that answers an exception, in the scope its condition leaves', function (string $method, Closure $throw, int $status, array $properties, bool $statusRead = true): void {
    ensureFixtureAvailable(FixtureRunner::available());
    require_once fixtureSourcePath('app/Exceptions/ArmScopedRenderer.php');

    $exception = $throw();
    $returns = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable('app/Exceptions/ArmScopedRenderer.php', ArmScopedRenderer::class, $method, param: 'e', narrowType: $exception::class, exactly: true))->returns;
    expect($returns)->toHaveCount(1);
    $response = $returns[0]->type;
    assert($response instanceof ClassT);
    $schema = schemaConverter()->convert($response->typeArgs[0]);

    app(ExceptionHandler::class)->renderable(static fn (Throwable $e) => (new ArmScopedRenderer)->{$method}($e));
    Route::get('refused', static fn () => throw $exception);
    $sent = $this->get('refused');

    expect($response->typeArgs[1] instanceof LiteralT ? $response->typeArgs[1]->value : null)->toBe($statusRead ? $status : null)
        ->and($sent->getStatusCode())->toBe($status)
        ->and($schema['properties'])->toEqual($properties)
        ->and((new SchemaCheck(ContractIndex::fromArray([
            'openapi' => '3.2.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => ['Subject' => $schema]],
        ])))->check(json_decode((string) $sent->getContent()), ['components', 'schemas', 'Subject'], $method))->toBe([]);
})->with(static function (): iterable {
    $invalid = static fn (): Throwable => ValidationException::withMessages(['name' => ['The name is taken.']]);
    $missing = static fn (): Throwable => new NotFoundHttpException('Gone.');
    $conflict = static fn (): Throwable => new ConflictHttpException('Taken.');
    $teapot = static fn (): Throwable => new HttpException(418, 'Short and stout.');
    $failed = static fn (): Throwable => new RuntimeException('Boom.');

    [$integer, $string] = [['type' => 'integer'], ['type' => 'string']];
    $is = static fn (bool|int $value): array => ['type' => is_int($value) ? 'integer' : 'boolean', 'const' => $value];
    $errors = ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => $string]];

    yield 'a property and a method of the class tested' => ['tested', $invalid, 422, ['status' => $integer, 'errors' => $errors]];
    yield 'an arm testing two classes' => ['tested', $conflict, 400, ['status' => $integer, 'known' => $is(true)]];
    yield 'a method of the interface tested' => ['tested', $teapot, 400, ['status' => $integer, 'detail' => $string]];
    yield 'the default' => ['tested', $failed, 500, ['status' => $is(500)]];
    yield 'a class named by a match on it' => ['named', $conflict, 409, ['status' => $integer, 'conflict' => $is(true)]];
    yield 'the second class an arm names' => ['named', $missing, 404, ['detail' => $string]];
    yield 'a class nothing names' => ['named', $failed, 500, ['status' => $is(500)]];
    // The first arm names its parent, which is not its class.
    yield 'a match on get_class()' => ['namedByFunction', $missing, 500, ['status' => $is(500)]];
    // The first arm's condition holds only for a 404, which a conflict is not: the status is any.
    yield 'an arm testing more than the class' => ['gated', $conflict, 409, ['code' => $integer], false];
    // The class compared is the previous exception's, so no arm is ruled out by the one thrown.
    yield 'an exception bound to another first' => ['unwrapped', static fn (): Throwable => new LogicException('Boom.', previous: $conflict()), 409, ['conflict' => $is(true)]];
    yield 'a class named by a constant' => ['namedByValue', $conflict, 409, ['conflict' => $is(true)]];
    yield 'a class named by a string' => ['namedByValue', $missing, 404, ['missing' => $is(true)]];
    yield 'a class no string names' => ['namedByValue', $failed, 500, ['status' => $is(500)]];
    // The arms name subclasses of it, and what is thrown is the class itself.
    yield 'a parent of the classes named' => ['named', $teapot, 500, ['status' => $is(500)]];
    // Read in source order, so a default written first is the answer, as PHP gives here.
    yield 'a default before a subclass' => ['defaultFirst', $teapot, 500, ['status' => $is(500)]];
    yield 'a default before a status' => ['defaultBeforeStatus', $conflict, 500, ['status' => $is(500)]];
    yield 'a default before a message' => ['defaultBeforeMessage', $conflict, 500, ['status' => $is(500)]];
    yield 'a default before a parent class' => ['defaultBeforeParent', $conflict, 500, ['status' => $is(500)]];
    yield 'a match on the parent of the class' => ['namedByParent', $conflict, 400, ['refused' => $is(true)]];
})->group('fixture');

it('leaves the exception to the framework where the arm naming it does', function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
    require_once fixtureSourcePath('app/Exceptions/ArmScopedRenderer.php');

    $returns = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable('app/Exceptions/ArmScopedRenderer.php', ArmScopedRenderer::class, 'left', param: 'e', narrowType: NotFoundHttpException::class))->returns;

    app(ExceptionHandler::class)->renderable(static fn (Throwable $e) => (new ArmScopedRenderer)->left($e));
    Route::get('refused', static fn () => throw new NotFoundHttpException('Gone.'));
    $this->getJson('refused')->assertStatus(404)->assertJsonPath('message', 'Gone.');

    expect($returns)->toHaveCount(1)
        ->and($returns[0]->type)->toEqual(new NullT);
})->group('fixture');

it('depends on what the class an arm names extends, though the arm is passed over', function (bool $exactly): void {
    ensureFixtureAvailable(FixtureRunner::available());

    // Made to extend a conflict, it could be what was thrown, and a kept answer would be stale.
    $files = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable('app/Exceptions/ArmScopedRenderer.php', ArmScopedRenderer::class, 'namedElsewhere', param: 'e', narrowType: ConflictHttpException::class, exactly: $exactly))->dependencyFiles;

    expect(array_map(basename(...), $files))->toContain('PortalRejectedException.php', 'PortalException.php');
})->with([true, false])->group('fixture');

it('reads the arm for a subclass where the class is not known to be exact', function (string $class): void {
    ensureFixtureAvailable(FixtureRunner::available());

    $returns = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable('app/Exceptions/ArmScopedRenderer.php', ArmScopedRenderer::class, 'missing', param: 'e', narrowType: $class))->returns;
    $response = $returns[0]->type;
    assert($response instanceof ClassT);

    // A request made before a class could be called exact, by an extension say, is answered as it was then.
    expect($returns)->toHaveCount(1)
        ->and($response->typeArgs[1])->toEqual(new LiteralT(404));
})->with([HttpException::class, RuntimeException::class])->group('fixture');

it('reads a renderer twice only where an arm names a subclass', function (string $method, bool $isShared): void {
    ensureFixtureAvailable(FixtureRunner::available());

    expect(FixtureRunner::sharesExactness('app/Exceptions/ArmScopedRenderer.php', ArmScopedRenderer::class, $method, 'e', HttpException::class))->toBe($isShared);
})->with(['an arm for a subclass' => ['missing', false], 'no such arm' => ['missingTested', true]])->group('fixture');

it('reads every return of a renderer that binds its exception to another', function (): void {
    ensureFixtureAvailable(FixtureRunner::available());

    // What it holds by then is no LogicException, which says nothing of the one it was handed.
    $returns = ActionAnalysis::fromArray(FixtureRunner::analyzeCallable('app/Exceptions/ArmScopedRenderer.php', ArmScopedRenderer::class, 'wrapped', param: 'e', narrowType: LogicException::class, every: true))->returns;

    expect($returns)->toHaveCount(1);
})->group('fixture');
