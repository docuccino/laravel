<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateConfig;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateFacts;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateParameters;

/**
 * The pure builder that turns a config + recovered facts into the JSON:API pagination query params.
 * Dataset-driven over the length/simple/cursor modes, the renamed-parameter path, the call-site
 * size overrides, and the no-terminal degradation (contributes nothing).
 */
function paginateFacts(bool $paginates = true, ?int $max = null, ?int $default = null): JsonApiPaginateFacts
{
    $facts = new JsonApiPaginateFacts;
    $facts->paginates = $paginates;
    $facts->maxResultsOverride = $max;
    $facts->defaultSizeOverride = $default;

    return $facts;
}

/**
 * The schema each parameter publishes, by name.
 *
 * @return array<string, array<string, mixed>>
 */
function paginationSchemas(JsonApiPaginateConfig $config, JsonApiPaginateFacts $facts): array
{
    $operation = new OperationDraft;
    foreach ((new JsonApiPaginateParameters)->build($config, $facts, Contribution::integration('json-api-paginate')) as $fact) {
        $operation->state($fact);
    }

    return array_column(stripDocuccino($operation->freeze()->toArray())['parameters'] ?? [], 'schema', 'name');
}

it('contributes nothing when the chain reaches no jsonPaginate terminal', function (): void {
    expect(paginationSchemas(new JsonApiPaginateConfig, paginateFacts(paginates: false)))->toBe([]);
});

it('emits page[number]/page[size] for length and simple modes', function (string $mode): void {
    $config = new JsonApiPaginateConfig(defaultSize: 30, maxResults: 30, mode: $mode);

    $byName = paginationSchemas($config, paginateFacts());

    expect(array_keys($byName))->toBe(['page[number]', 'page[size]']);
    expect($byName['page[number]'])->toBe(['type' => 'integer', 'default' => 1, 'minimum' => 1])
        ->and($byName['page[size]'])->toBe(['type' => 'integer', 'default' => 30, 'minimum' => 1, 'maximum' => 30]);
})->with([
    'length' => [JsonApiPaginateConfig::MODE_LENGTH],
    'simple' => [JsonApiPaginateConfig::MODE_SIMPLE],
]);

it('emits page[cursor]/page[size] under cursor mode (no page[number])', function (): void {
    $config = new JsonApiPaginateConfig(mode: JsonApiPaginateConfig::MODE_CURSOR);

    $byName = paginationSchemas($config, paginateFacts());

    expect(array_keys($byName))->toBe(['page[cursor]', 'page[size]']);
    expect($byName['page[cursor]'])->toBe(['type' => 'string']);
});

it('honours renamed parameter names from config', function (): void {
    $config = new JsonApiPaginateConfig(
        pageParameter: 'p',
        numberParameter: 'num',
        sizeParameter: 'sz',
    );

    $byName = paginationSchemas($config, paginateFacts());

    expect(array_keys($byName))->toBe(['p[num]', 'p[sz]']);
});

it('lets call-site jsonPaginate($max, $default) arguments override the config sizes', function (): void {
    $config = new JsonApiPaginateConfig(defaultSize: 30, maxResults: 30);

    $byName = paginationSchemas($config, paginateFacts(max: 100, default: 10));

    expect($byName['page[size]'])->toBe(['type' => 'integer', 'default' => 10, 'minimum' => 1, 'maximum' => 100]);
});

it('publishes a default above the maximum as the maximum, the size the package pages by', function (?int $max, ?int $default, int $pagesBy): void {
    // jsonPaginate() reads the size with the default as its fallback and clamps the result to the maximum,
    // so a request that sends no size is served the maximum. OAS also requires a default to conform to
    // its schema: an unclamped one is a value the published maximum calls invalid.
    $config = new JsonApiPaginateConfig(defaultSize: 30, maxResults: 30);

    $byName = paginationSchemas($config, paginateFacts(max: $max, default: $default));

    expect($byName['page[size]'])->toBe(['type' => 'integer', 'default' => $pagesBy, 'minimum' => 1, 'maximum' => $max]);
})->with([
    'a call-site maximum below the configured default' => [10, null, 10],
    'a call-site default above the call-site maximum' => [50, 80, 50],
    'a call-site default equal to the call-site maximum' => [50, 50, 50],
]);
