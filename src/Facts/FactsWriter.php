<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Facts;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\Access;
use Docuccino\Core\Facts\DiagnosticReader;
use Docuccino\Core\Facts\Fact;
use Docuccino\Core\Facts\FactReader;
use Docuccino\Core\Facts\LiteralObjects;
use Docuccino\Core\Facts\SecurityFact;
use Docuccino\Core\Facts\TypedFact;
use Docuccino\Core\Facts\TypeReferences;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Links\OperationLinks;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Core\Provenance\MessagePaths;
use Docuccino\Core\Support\Hydrate;
use Docuccino\Core\Support\JsonValue;
use Docuccino\Core\Workflows\DeclaredSteps;
use Docuccino\Laravel\DocuccinoServiceProvider;
use Docuccino\Laravel\Links\ResponseLinkFacts;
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
     * @param  list<array<string, mixed>>  $diagnostics  as {@see diagnostics()} states them
     * @param  list<array<string, mixed>>  $webhooks  as {@see webhooks()} states them
     */
    public static function write(array $operations, array $types = [], array $diagnostics = [], array $webhooks = []): string
    {
        // The names the document publishes, not the ones that turned on which route came first.
        $components = $operations === [] ? null : $operations[0][0]->components;
        foreach ($operations as [$context]) {
            if ($context->components !== $components) {
                throw new LogicException('A bundle holds the operations of one document: what is found of one depends on its settings.');
            }
        }
        [$renames, $published] = self::names($components ?? new ComponentRegistry);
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
            ...($webhooks === [] ? [] : ['webhooks' => $webhooks]),
            ...($diagnostics === [] ? [] : ['diagnostics' => $diagnostics]),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * What a build that kept its facts found of the webhooks among its operations.
     *
     * @param  list<OperationFragment>  $fragments
     * @return list<array<string, mixed>>
     */
    public static function webhooks(array $fragments, ComponentRegistry $components): array
    {
        [$renames, $published] = self::names($components);
        $stated = static function (array $sent) use ($renames, $published): array {
            /** @var array<string, mixed> $sent */
            $fact = FactReader::read($sent, 'fact', new ValueReader);

            // What cannot be read is sent as it is, for the core to report.
            return FactReader::renamedIn($fact === null ? $sent : self::inBundle($fact, $published)->toArray(), ...$renames);
        };

        return array_map(static fn (OperationFragment $webhook): array => [
            'name' => $webhook->path,
            'method' => strtoupper($webhook->method),
            'facts' => array_map($stated, $webhook->facts ?? []),
        ], array_values(array_filter($fragments, static fn (OperationFragment $fragment): bool => $fragment->webhook)));
    }

    /** @return array{array{array<string, string>, array<string, string>, array<string, string>}, list<string>} the names a document publishes, and what refers to each type before it has one */
    private static function names(ComponentRegistry $components): array
    {
        return [
            [$components->schemaRenames(), $components->responseRenames(), $components->securitySchemeRenames()],
            array_map(static fn (int|string $slot): string => TypeReferences::to((string) $slot), array_keys($components->schemas())),
        ];
    }

    /**
     * What was reported of the application, each path in it relative to the project. One the core would refuse is
     * reported to `$problems` and left out, and so is a source outside the project.
     *
     * @param  list<Diagnostic>  $reported
     * @return list<array<string, mixed>>
     */
    public static function diagnostics(array $reported, MessagePaths $paths, ValueReader $problems = new ValueReader): array
    {
        $sent = array_map(static fn (Diagnostic $diagnostic): array => [
            ...$diagnostic->toArray(),
            'message' => $paths->relative($diagnostic->message),
            ...($diagnostic->help === null ? [] : ['help' => $paths->relative($diagnostic->help)]),
        ], $reported);

        return array_map(static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(), DiagnosticReader::read($sent, $problems));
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
        $links = $context->notes()->all()[OperationLinks::CHANNEL][ResponseLinkFacts::signature($context)] ?? [];
        $steps = [];
        foreach ($context->notes()->all()[DeclaredSteps::CHANNEL] ?? [] as $workflow => $declared) {
            foreach (DeclaredSteps::decode($declared) as $step) {
                unset($step['route']);
                $step = array_filter($step, static fn (mixed $part): bool => ! in_array($part, [null, '', []], true));
                // Names, though PHP has a list where they are numbers.
                foreach (array_intersect_key($step, ['parameters' => true, 'outputs' => true]) as $member => $named) {
                    $step[$member] = (object) ($member === 'outputs' ? Hydrate::stringMap($named) : $named);
                }
                $steps[] = ['workflow' => (string) $workflow, ...$step];
            }
        }

        return [
            'method' => strtoupper($context->httpMethod()),
            'path' => OasPath::of($context->route->uri),
            ...($host === null ? [] : ['host' => $host]),
            'handler' => $context->actionLabel(),
            'security' => SecurityFact::asObjects(SecurityFact::renamed($access['security'], $renames[2])),
            'authorization' => $access['authorization'],
            ...($links === [] ? [] : ['links' => JsonValue::decode($links[0])]),
            ...($steps === [] ? [] : ['workflowSteps' => $steps]),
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
