<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Draft\SchemaNotes;
use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Extensions\Validation\DefaultValidationRulesToSchema;
use Docuccino\Core\Extensions\Validation\RuleSet;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\NullTypeEngine;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Laravel\Integrations\Support\RuleParsing;
use Docuccino\Laravel\Integrations\Validation\RuleOrdering;
use Docuccino\Laravel\Integrations\Validation\ValidationIntegration;
use Docuccino\Laravel\Tests\Fixtures\MockHints\ProfileController;
use Docuccino\Laravel\Tests\Fixtures\MockHints\ProfileRequest;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;

/*
 * A limit no schema can hold is left out of the field and reported, and rules no example can be made for cost the
 * field its example. Neither costs the document the route.
 */
beforeEach(function (): void {
    /** @return array{object, list<Diagnostic>} what field `f` publishes under the rules, and what was reported */
    $this->publish = static function (string ...$rules): array {
        $parsed = array_merge(...array_map(static fn (string $rule): array => RuleParsing::tokens($rule), $rules));
        $result = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert(
            (new RuleOrdering)->order(ruleSetNormalizer()->normalize(new RuleSet(['f' => $parsed]))),
            new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, new ComponentRegistry, new RepresentationPolicy),
        );

        return [(object) json_decode((string) json_encode(SchemaNotes::rendered($result->schema)['properties']['f'] ?? [])), $result->diagnostics];
    };
});

it('leaves out a limit no schema can hold, and says so once for the field', function (string $rules, array $limits, string $named): void {
    [$schema, $diagnostics] = ($this->publish)($rules);

    // An example is in here too where there is one: `string|max:2.5` with "example" is a value Laravel refuses.
    expect(array_diff_key((array) $schema, ['type' => 1]))->toBe($limits)
        ->and(array_map(static fn (Diagnostic $d): array => [$d->severity->value, $d->code, $d->message], $diagnostics))->toBe([[
            'warning', 'validation.impossible-limit', "A rule on field \"f\" sets a limit that no schema can hold, so it was left out: {$named}.",
        ]]);
})->with([
    'a negative length' => ['string|min:-1', [], 'minLength'],
    'a fraction of a length' => ['string|max:2.5', [], 'maxLength'],
    'a negative size, which is both' => ['string|size:-1', [], 'minLength, maxLength'],
    'a negative count' => ['list|min:-1', [], 'minItems'],
    'a fraction of a count' => ['list|max:2.5', [], 'maxItems'],
    'one limit of two' => ['string|between:-2,5', ['maxLength' => 5], 'minLength'],
    'a step of nothing' => ['integer|multiple_of:0', [], 'multipleOf'],
    'a step backwards' => ['integer|multiple_of:-5', [], 'multipleOf'],
    'a number too large for JSON' => ['numeric|min:1.5e400|max:9', ['maximum' => 9], 'minimum'],
]);

it('keeps a limit however its number is written', function (string $rules, array $limits): void {
    [$schema, $diagnostics] = ($this->publish)($rules);

    expect(array_diff_key((array) $schema, ['type' => 1, 'example' => 1]))->toEqual($limits)
        ->and($diagnostics)->toBe([]);
})->with([
    'a whole number as a fraction' => ['string|max:5.0', ['maxLength' => 5]],
    'a size' => ['string|size:4.0', ['minLength' => 4, 'maxLength' => 4]],
    'both ends' => ['string|between:1.0,5.0', ['minLength' => 1, 'maxLength' => 5]],
    'a count' => ['list|max:3.0', ['maxItems' => 3]],
    'a very large one' => ['string|max:1.0e20', ['maxLength' => 1.0e20]],
    'nought with a sign' => ['string|min:-0.0', ['minLength' => 0]],
    'a negative number' => ['numeric|min:-1.5', ['minimum' => -1.5]],
    'a fraction of a step' => ['numeric|multiple_of:0.5', ['multipleOf' => 0.5]],
]);

/** Laravel takes no value here, and `^\d{4,2}$` is a pattern nowhere. */
it('publishes digits of any count where the counts are the wrong way round', function (): void {
    [$schema] = ($this->publish)('digits_between:4,2');

    expect(Validator::make(['f' => '123'], ['f' => 'digits_between:4,2'])->passes())->toBeFalse()
        ->and((array) $schema)->toBe(['type' => 'string', 'pattern' => '^\d+$'])
        ->and((array) ($this->publish)('max_digits:0')[0])->toBe(['type' => 'string', 'pattern' => '^\d+$'])
        ->and((array) ($this->publish)('digits_between:2,2')[0])->toMatchArray(['pattern' => '^\d{2,2}$', 'example' => '12']);
});

/** Each of these stopped the build of its route. */
it('publishes a field no example can be made for without one', function (string $rules, array $schema): void {
    expect(array_diff_key((array) ($this->publish)($rules)[0], ['description' => 1]))->toEqual($schema);
})->with([
    'accepted beside base64' => ['accepted|base64', ['type' => 'string', 'contentEncoding' => 'base64', 'const' => true]],
    'declined beside a date' => ['declined|date_format:Y-m-d', ['type' => 'string', 'format' => 'date', 'const' => false]],
]);

it('keeps the route', function (): void {
    app()->instance(TypeEngine::class, WorkbenchEngine::make(analysisOverrides: [
        ProfileRequest::class.'::rules' => new ActionAnalysis(returns: [new ReturnSite(new ArrayShapeT([
            new ArrayShapeField('email', new LiteralT('declined|date_format:Y-m-d')),
            new ArrayShapeField('per_page', new LiteralT('required|integer')),
        ]), new SourceLocation(''))]),
    ]));

    /** @var Router $router */
    $router = app('router');
    $router->get('api/contradicting', [ProfileController::class, 'index']);
    $router->post('api/contradicting', [ProfileController::class, 'store']);

    $result = generateDocument();
    $path = $result->document->toArray()['paths']['/api/contradicting'];

    expect(array_column($path['get']['parameters'], 'name'))->toContain('email', 'per_page')
        ->and($path['post'])->toHaveKey('requestBody');
});
