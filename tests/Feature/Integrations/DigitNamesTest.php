<?php

declare(strict_types=1);

use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ListT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Tests\Fixtures\DigitNames\AnswersController;
use Docuccino\Laravel\Tests\Fixtures\DigitNames\AnswersRequest;
use Docuccino\Laravel\Tests\Fixtures\DigitNames\ScoreData;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Validator;

/*
 * PHP makes an integer of an array key that is all digits. Laravel still takes it as the name of an input, so the
 * document names that input as any other.
 */
beforeEach(function (): void {
    $script = static fn (string $class, string $method): callable => TraceScript::forMethod((string) (new ReflectionClass($class))->getFileName(), $class, $method);
    $this->build = static fn (string $verb, string $action): GenerationResult => localityBuild(
        static fn (Router $router) => $router->addRoute($verb, 'api/answers', [AnswersController::class, $action]),
        static fn () => WorkbenchEngine::make(
            classOverrides: [ScoreData::class => new ClassMetadata(ScoreData::class, [
                new PropertyMetadata('answer', ScalarT::string()),
                new PropertyMetadata('marks', new ListT(ScalarT::int())),
            ])],
            // `10` is a field only the returned shape shows.
            analysisOverrides: [AnswersRequest::class.'::rules' => new ActionAnalysis(returns: [new ReturnSite(new ArrayShapeT([
                new ArrayShapeField('3', new LiteralT('required|string')),
                new ArrayShapeField('10', new LiteralT('required|boolean')),
            ]), new SourceLocation(''))])],
            traceOverrides: [
                AnswersRequest::class.'::rules' => $script(AnswersRequest::class, 'rules'),
                AnswersRequest::class.'::prepareForValidation' => $script(AnswersRequest::class, 'prepareForValidation'),
                AnswersController::class.'::inline' => $script(AnswersController::class, 'inline'),
                ScoreData::class.'::rules' => $script(ScoreData::class, 'rules'),
            ],
        ),
    );
});

afterEach(fn () => removeFragmentCacheDirs('digit-names'));

it('names an input that is all digits as it is sent', function (string $verb, string $action, array $parameters, array $members, array $mandatory): void {
    // What the document has to agree with: Laravel requires the input `3`.
    expect(Validator::make([], ['3' => 'required|string'])->errors()->keys())->toEqual(['3'])
        ->and(Validator::make(['3' => 'yes'], ['3' => 'required|string'])->passes())->toBeTrue();

    $result = ($this->build)($verb, $action);
    $document = emittedArray($result);
    $operation = $document['paths']['/api/answers'][strtolower($verb)];
    $body = $operation['requestBody']['content']['application/json']['schema'] ?? [];
    $body = isset($body['$ref']) ? $document['components']['schemas'][basename($body['$ref'])] : $body;

    $required = [...array_column(array_filter($operation['parameters'] ?? [], static fn (array $parameter): bool => $parameter['required']), 'name'), ...$body['required'] ?? []];
    $names = static function (array $names): array {
        sort($names, SORT_STRING);

        return $names;
    };

    // A route that fails is published without its inputs.
    expect(array_column(diagnosticRecords($result->diagnostics), 'code'))->not->toContain('route.build-failed')
        ->and($names(array_column($operation['parameters'] ?? [], 'name')))->toBe($names($parameters))
        ->and($names(array_map(strval(...), array_keys($body['properties'] ?? []))))->toBe($names($members))
        ->and($names($required))->toBe($names($mandatory));
})->with([
    // `8` and `9` are copied from headers, which are what a caller sends.
    'a form request' => ['POST', 'store', ['X-Attempt', 'X-Trace'], ['3', '4', '5', '6', '7', '10', 'items'], ['X-Attempt', 'X-Trace', '3', '10']],
    'a form request beside a body attribute' => ['PUT', 'update', [], ['3', '4', '5', '6', '7', '10', 'items'], ['3', '10']],
    'a form request of a read' => ['GET', 'index', ['3', '4', '5', '6[name]', '7', '10', 'items[0][x]'], [], ['3', '6[name]', '10', 'items[0][x]']],
    'inline rules' => ['POST', 'inline', [], ['3', '4', '5'], ['3']],
    'a data object' => ['POST', 'score', [], ['3', '4'], ['3', '4']],
]);

it('says which input has a rule it cannot read', function (string $verb, string $action): void {
    $messages = array_column(diagnosticRecords(($this->build)($verb, $action)->diagnostics), 'message');

    foreach (['4', '5'] as $field) {
        expect(array_filter($messages, static fn (string $message): bool => str_contains($message, 'alidation field "'.$field.'"')))->toHaveCount(1);
    }
})->with([['POST', 'store'], ['POST', 'inline']]);

it('names the field a header is copied to in a notice about its rules', function (): void {
    expect(array_column(diagnosticRecords(($this->build)('POST', 'store')->diagnostics), 'message'))
        ->toContain('No transformer handled validation rule "trace_id" on field "8"; the property stays permissive.');
});

it('publishes a component that is all digits from the cache as from the code', function (): void {
    $cold = (new UirEmitter)->emit(($this->build)('GET', 'named')->document);
    fragmentCacheDir('digit-names');
    ($this->build)('GET', 'named');

    expect((new UirEmitter)->emit(($this->build)('GET', 'named')->document))->toBe($cold)
        ->and(array_map(strval(...), array_keys(json_decode($cold, true)['components']['schemas'])))->toEqualCanonicalizing(['0', '1', '404'])
        // Names 0 and 1 alone would be a list to PHP.
        ->and($cold)->not->toMatch('/"(schemas|properties)": \[/');
});
