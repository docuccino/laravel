<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\JsonApiPaginate;

use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Patch\Contribution;

/**
 * Turns a {@see JsonApiPaginateConfig} plus the recovered {@see JsonApiPaginateFacts} into the pagination
 * query parameters the package resolves: bracketed `page[number]`/`page[size]` in length or simple mode,
 * `page[cursor]`/`page[size]` in cursor mode. Pure, so every config/override combination is dataset-testable
 * without a pipeline.
 */
final class JsonApiPaginateParameters
{
    /**
     * @return list<ParameterFact>
     */
    public function build(JsonApiPaginateConfig $config, JsonApiPaginateFacts $facts, Contribution $by): array
    {
        if (! $facts->paginates) {
            return [];
        }

        // Call-site arguments (jsonPaginate($maxResults, $defaultSize)) override config.
        $defaultSize = $facts->defaultSizeOverride ?? $config->defaultSize;
        $maxResults = $facts->maxResultsOverride ?? $config->maxResults;

        // The package clamps every size to the maximum, the default included, so a default above it pages
        // by the maximum.
        $size = new ParameterFact(
            'query',
            $config->bracket($config->sizeParameter),
            'int',
            required: false,
            by: $by,
            description: 'Number of results per page.',
            default: min($defaultSize, $maxResults),
            minimum: 1,
            maximum: $maxResults,
        );

        if ($config->mode === JsonApiPaginateConfig::MODE_CURSOR) {
            return [
                new ParameterFact(
                    'query',
                    $config->bracket($config->cursorParameter),
                    'string',
                    required: false,
                    by: $by,
                    description: 'Opaque cursor for the next/previous page.',
                ),
                $size,
            ];
        }

        return [
            new ParameterFact(
                'query',
                $config->bracket($config->numberParameter),
                'int',
                required: false,
                by: $by,
                description: 'Page number.',
                default: 1,
                minimum: 1,
            ),
            $size,
        ];
    }
}
