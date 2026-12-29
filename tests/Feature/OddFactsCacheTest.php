<?php

declare(strict_types=1);

use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Laravel\Tests\Fixtures\OperationFacts\OddlyStatedController;
use Docuccino\Laravel\Tests\Support\CountingTypeEngine;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;

afterEach(fn () => removeFragmentCacheDirs('odd-facts'));

/** An application may write what no bundle may carry, and its routes are cached like any other's. */
it('builds a route once, whatever was said of it', function (string $action, array $security = []): void {
    $engine = new CountingTypeEngine(WorkbenchEngine::make());
    app()->instance(TypeEngine::class, $engine);
    app('router')->get('api/odd/'.$action, [OddlyStatedController::class, $action])->middleware('auth');
    setDocuments(['odd' => [
        'info' => ['title' => 'Odd', 'version' => '1.0.0'],
        'routes' => ['include' => ['api/odd/*']],
        'security' => ['auth_middleware' => 'auth*', 'schemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']], ...$security],
    ]]);
    fragmentCacheDir('odd-facts');

    $cold = generateDocument(key: 'odd');
    expect($engine->analyzeCount)->toBe(1)
        // Or the setting reached no operation, and the row says nothing.
        ->and(isset($cold->document->toArray()['paths']['/api/odd/plain']['get']['security']))->toBe($security !== []);

    $warm = generateDocument(key: 'odd');
    expect($engine->analyzeCount)->toBe(1)
        ->and((new UirEmitter)->emit($warm->document))->toBe((new UirEmitter)->emit($cold->document))
        ->and(diagnosticRecords($warm->diagnostics))->toBe(diagnosticRecords($cold->diagnostics));
})->with([
    'a requirement with no list around it' => ['plain', ['default' => ['bearer' => ['read']]]],
    'a scheme with nothing after it' => ['plain', ['default' => [['bearer' => null]]]],
    'a scope with no list around it' => ['plain', ['default' => [['bearer' => 'read']]]],
    'a scope that is a number' => ['plain', ['default' => [['bearer' => [1]]]]],
    'an empty scope' => ['plain', ['default' => [['bearer' => ['']]]]],
    'a scheme in a list' => ['plain', ['default' => [['bearer']]]],
    'a group with no name' => ['unnamedGroup'],
    'a line break in a group' => ['brokenGroup'],
    'an empty operation id' => ['noId'],
    'a scheme with no name' => ['unnamedScheme'],
    'an ability with no name' => ['unnamedAbility'],
]);
