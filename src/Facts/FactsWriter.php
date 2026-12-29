<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Facts;

use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Laravel\DocuccinoServiceProvider;
use Docuccino\Laravel\Routing\OasPath;
use stdClass;

/**
 * Writes the facts found on each route as a bundle, the JSON of docs/design/multi-language.md §4. No build
 * writes one yet: it exists so tests can prove a document survives the trip. `packages` is therefore left
 * empty rather than filled for a reader that does not exist.
 *
 * @internal
 */
final class FactsWriter
{
    /**
     * @param  list<array{RouteContext, list<ParameterFact>}>  $operations
     */
    public static function write(array $operations): string
    {
        return json_encode([
            'facts' => '0.1',
            'adapter' => [
                'name' => 'docuccino/laravel',
                'version' => DocuccinoServiceProvider::VERSION,
                'language' => 'php',
                'framework' => 'laravel',
            ],
            'packages' => new stdClass,
            'types' => new stdClass,
            'operations' => array_map(static fn (array $operation): array => self::operation(...$operation), $operations),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  list<ParameterFact>  $facts
     * @return array<string, mixed>
     */
    private static function operation(RouteContext $context, array $facts): array
    {
        $host = $context->route->domain;

        return [
            'method' => strtoupper($context->httpMethod()),
            'path' => OasPath::of($context->route->uri),
            ...($host === null ? [] : ['host' => $host]),
            'handler' => $context->actionLabel(),
            'facts' => array_map(static fn (ParameterFact $fact): array => $fact->toArray(), $facts),
        ];
    }
}
