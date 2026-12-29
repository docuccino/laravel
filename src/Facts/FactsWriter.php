<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Facts\Access;
use Docuccino\Core\Facts\FactType;
use Docuccino\Core\Facts\SecurityFact;
use Docuccino\Laravel\DocuccinoServiceProvider;
use Docuccino\Laravel\Routing\OasPath;
use LogicException;
use stdClass;

/**
 * Writes the facts found on each route as a bundle, the JSON of docs/design/multi-language.md §4.
 * Only tests call it, to prove a document survives the trip. `packages` is left empty: nothing reads it.
 *
 * @internal
 */
final class FactsWriter
{
    /**
     * @param  list<array{RouteContext, OperationDraft, list<array<string, mixed>>}>  $operations  each as its build
     *                                                                                             left it, and its facts
     * @param  array<string, array<string, mixed>>  $types  as {@see TypeFacts::of()} states them
     */
    public static function write(array $operations, array $types = []): string
    {
        // The names the document publishes, not the ones that turned on which route came first.
        $components = $operations === [] ? null : $operations[0][0]->components;
        foreach ($operations as [$context]) {
            if ($context->components !== $components) {
                throw new LogicException('A bundle holds the operations of one document: what is found of one depends on its settings.');
            }
        }
        $renames = $components?->securitySchemeRenames() ?? [];
        $names = $components?->schemaRenames() ?? [];
        $schemes = ComponentNames::rekey($components?->securitySchemes() ?? [], $renames);

        return json_encode([
            'facts' => '0.1',
            'adapter' => [
                'name' => 'docuccino/laravel',
                'version' => DocuccinoServiceProvider::VERSION,
                'language' => 'php',
                'framework' => 'laravel',
            ],
            'packages' => new stdClass,
            ...($schemes === [] ? [] : ['securitySchemes' => $schemes]),
            'types' => (object) $types,
            'operations' => array_map(static fn (array $operation): array => self::operation($operation[0], $operation[1], $operation[2], $renames, $names), $operations),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param  list<array<string, mixed>>  $facts
     * @param  array<string, string>  $renames
     * @param  array<string, string>  $names  of the types
     * @return array<string, mixed>
     */
    private static function operation(RouteContext $context, OperationDraft $operation, array $facts, array $renames, array $names): array
    {
        $host = $context->route->domain;
        $access = Access::of($operation, $context->document->documentSecurity());

        return [
            'method' => strtoupper($context->httpMethod()),
            'path' => OasPath::of($context->route->uri),
            ...($host === null ? [] : ['host' => $host]),
            'handler' => $context->actionLabel(),
            'security' => SecurityFact::asObjects(SecurityFact::renamed($access['security'], $renames)),
            'authorization' => $access['authorization'],
            'facts' => array_map(static fn (array $fact): array => FactType::renamedIn(SecurityFact::renamedIn($fact, $renames), $names), $facts),
        ];
    }
}
