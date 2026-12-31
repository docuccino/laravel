<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\QueryBuilder;

use Docuccino\Core\Extensions\Contracts\EnvironmentDigestContributor;

/**
 * Contributes the effective `spatie/laravel-query-builder` config (the renamable filter/sort/include/
 * fields parameter names + which lists refuse) to the environment digest (design §10, A4). Renaming
 * `query-builder.parameters.filter` changes every documented QB parameter name but touches no route
 * file, so it must key the warm-fragment cache. Gated with the QueryBuilder integration; the same
 * {@see QueryBuilderConfig} the extension is wired from is injected so the digest tracks the live bag.
 *
 * Only the PACKAGE's bag belongs here. `QueryBuilderConfig::$filterDescriptions` comes from Docuccino's
 * own per-document `integrations.query_builder` bag, which `DocumentConfig::hash()` already folds into
 * the `configHash` the fragment key is built from — and this contributor is document-agnostic, so a
 * per-document value could not be read here truthfully anyway.
 */
final class QueryBuilderConfigDigestContributor implements EnvironmentDigestContributor
{
    public function __construct(private readonly QueryBuilderConfig $config) {}

    public function digest(): string
    {
        return implode("\0", [
            'query-builder',
            $this->config->filter,
            $this->config->sort,
            $this->config->include,
            $this->config->fields,
            // Which lists refuse decides which errors are documented.
            ...array_map(fn (string $list): string => in_array($list, $this->config->lenient, true) ? 'lenient' : 'strict', ['filters', 'sorts', 'includes']),
            // The suffixes shape the documented include enum, so renaming one must re-document.
            $this->config->countSuffix,
            $this->config->existsSuffix,
            // The delimiter decides whether lists carry the comma-array contract at all.
            $this->config->delimiter,
            // Turning filter splitting off reshapes every filter without a delimiter of its own.
            $this->config->filterSplitting ? 'split' : 'whole',
            // Whether the bag was there at all, which is a fact of its own and not a value: publishing
            // the package's config file writes its DEFAULTS, so every value above can stay identical
            // while the per-route "config was not readable" diagnostic stops being raised. Without this
            // an author who followed that diagnostic's own advice would rebuild and still be told it.
            $this->config->recovered ? 'published' : 'defaulted',
        ]);
    }
}
