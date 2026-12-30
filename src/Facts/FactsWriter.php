<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Facts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Facts\Access;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\LiteralObjects;
use Docuccino\Core\Facts\SecurityFact;
use Docuccino\Core\Facts\TypedFact;
use Docuccino\Core\Facts\TypeReferences;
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
     * @param  list<array{RouteContext, OperationDraft, list<Fact>}>  $operations  each as built, with its facts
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
        $renames = [$components?->schemaRenames() ?? [], $components?->responseRenames() ?? [], $components?->securitySchemeRenames() ?? []];
        $published = array_map(static fn (int|string $slot): string => TypeReferences::to((string) $slot), array_keys($components?->schemas() ?? []));
        $schemes = ComponentNames::rekey($components?->securitySchemes() ?? [], $renames[2]);
        $responses = array_map(
            static fn (array $response): array => LiteralObjects::sent(ComponentNames::rename($response, $renames[0]), LiteralObjects::RESPONSE),
            ComponentNames::rekey($components?->responses() ?? [], $renames[1]),
        );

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
            ...($responses === [] ? [] : ['responses' => $responses]),
            'types' => (object) $types,
            'operations' => array_map(static fn (array $operation): array => self::operation($operation[0], $operation[1], $operation[2], $published, $renames), $operations),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param  list<Fact>  $facts
     * @param  list<string>  $published  what refers to each type of the bundle
     * @param  array{array<string, string>, array<string, string>, array<string, string>}  $renames  as {@see FactReader::renamedIn()} takes them
     * @return array<string, mixed>
     */
    private static function operation(RouteContext $context, OperationDraft $operation, array $facts, array $published, array $renames): array
    {
        $host = $context->route->domain;
        $access = Access::of($operation, $context->document->documentSecurity());

        return [
            'method' => strtoupper($context->httpMethod()),
            'path' => OasPath::of($context->route->uri),
            ...($host === null ? [] : ['host' => $host]),
            'handler' => $context->actionLabel(),
            'security' => SecurityFact::asObjects(SecurityFact::renamed($access['security'], $renames[2])),
            'authorization' => $access['authorization'],
            'facts' => array_map(static fn (Fact $fact): array => FactReader::renamedIn(self::inBundle($fact, $published)->toArray(), ...$renames), $facts),
        ];
    }

    /**
     * The fact with anything in place of a type the bundle does not hold. The document publishes nothing that names
     * it, so what stated it was replaced: a body inferred for a status that was declared to have none.
     *
     * @param  list<string>  $published
     */
    private static function inBundle(Fact $fact, array $published): Fact
    {
        if (! $fact instanceof TypedFact) {
            return $fact;
        }

        $unpublished = array_filter($fact->schemas(), static fn (array $schema): bool => array_diff(ComponentNames::references($schema), $published) !== []);

        return $unpublished === [] ? $fact : $fact->withSchemas(array_map(static fn (): array => [], $unpublished));
    }
}
