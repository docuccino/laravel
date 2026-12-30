<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Closure;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Document\Operation;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\TypedFact;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Identity\IdentityGenerator;
use Docuccino\Core\Identity\OperationIdentities;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Core\Provenance\MessagePaths;
use Docuccino\Laravel\Facts\FactsWriter;
use Docuccino\Laravel\Facts\TypeFacts;

/**
 * Stands between building the operations and assembling them, for {@see BundledBuild}: it puts the types of a
 * bundle in the place of every schema component the build registered, its webhooks in the place of the build's, and
 * its diagnostics in the place of what the build reported, or with no bundle keeps the build's own.
 */
final class BundledTypes
{
    /** No component's name can start so. */
    private const string MARK = 'bundle:';

    /** The parameter that keeps what the build answered until the names are settled, and is then taken away. */
    public const string FOUND = 'bundle:found';

    private ?ComponentRegistry $components = null;

    /** @var list<Diagnostic> */
    private array $reported = [];

    /** @var list<OperationFragment> */
    private array $fragments = [];

    /** @param  string  $key  the document's */
    public function __construct(
        private readonly ?FactsBundle $bundle = null,
        private readonly string $key = 'default',
        private readonly RepresentationPolicy $representation = new RepresentationPolicy,
    ) {}

    /** What a build hands its generator: the one bound, if any is. */
    public static function assembling(): ?Closure
    {
        return app()->bound(self::class) ? app(self::class)->handle(...) : null;
    }

    /**
     * The schema of a fact, each type it names marked as the bundle's: only {@see handle()} knows the slot it has,
     * and until then a component of the build may go by the same name.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function marked(array $schema): array
    {
        preg_match_all('~"#/components/schemas/([^"]+)"~', json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $named);

        return ComponentNames::rename($schema, array_combine($named[1], array_map(static fn (string $key): string => self::MARK.$key, $named[1])));
    }

    /**
     * Every type of the build, asked once it is over, since only then is it settled what is published.
     *
     * @return array<string, array<string, mixed>>
     */
    public function written(): array
    {
        $problems = new ValueReader;
        $types = TypeFacts::of($this->components ?? new ComponentRegistry, $problems, $this->representation->enumNaming);
        expect($problems->problems())->toBe([]);

        return $types;
    }

    /** @return list<array<string, mixed>> */
    public function webhooks(): array
    {
        return FactsWriter::webhooks($this->fragments, $this->components ?? new ComponentRegistry);
    }

    /**
     * The webhooks of the bundle, built from its facts alone. The types are filed already, so each has its slot.
     *
     * @param  array<string, string>  $slots
     * @return list<OperationFragment>
     */
    private function webhooksOf(FactsBundle $bundle, array $slots): array
    {
        return array_map(function (array $webhook) use ($slots): OperationFragment {
            ['name' => $name, 'method' => $method, 'facts' => $facts] = $webhook;
            $draft = new OperationDraft($this->representation);
            foreach ($facts as $fact) {
                $draft->state($fact instanceof TypedFact ? $fact->withSchemas(array_map(static fn (array $schema): array => ComponentNames::rename($schema, $slots), $fact->schemas())) : $fact);
            }
            $identity = new IdentityGenerator;
            $id = $identity->webhookId($identity->documentId($this->key), $method, $name);

            return new OperationFragment($name, strtolower($method), (new OperationIdentities)->stamp($draft->freeze(), $id), "{$method} webhooks.{$name}", webhook: true);
        }, $bundle->webhooks());
    }

    /**
     * What the build reported of the application, before anything was assembled.
     *
     * @return list<array<string, mixed>>
     */
    public function diagnostics(): array
    {
        $problems = new ValueReader;
        $diagnostics = FactsWriter::diagnostics($this->reported, app(MessagePaths::class), $problems);
        expect($problems->problems())->toBe([]);

        return $diagnostics;
    }

    /**
     * @param  list<OperationFragment>  $fragments
     * @param  list<Diagnostic>  $reported
     * @return array{list<OperationFragment>, list<Diagnostic>}
     */
    private function handle(array $fragments, ComponentRegistry $components, array $reported): array
    {
        $this->components = $components;
        $this->reported = $reported;
        $this->fragments = $fragments;
        if ($this->bundle === null) {
            return [$fragments, $reported];
        }

        // What nothing published reaches is in no bundle, and would contest a name that is.
        $components->retain(ComponentNames::reached([
            'operations' => array_map(static fn (OperationFragment $fragment): array => $fragment->operation->toArray(), $fragments),
            'components' => ['schemas' => $components->schemas(), 'responses' => $components->responses()],
        ]));
        $published = $components->schemaRenames();
        $ids = $components->schemaIds();
        $components->restore([...$components->snapshot(), 'schemas' => [], 'schemaIds' => [], 'schemaBases' => [], 'reservedIds' => []]);
        $slots = $this->bundle->fileTypes($components);
        // A type with an identity is the bundle's by that: a name it was given beside one that no longer reaches here is not.
        $keys = array_flip($components->schemaIds());
        foreach ($ids as $slot => $id) {
            if (isset($keys[$id])) {
                $published[$slot] = (string) array_search($keys[$id], $slots, true);
            }
        }
        $marked = array_combine(array_map(static fn (int|string $key): string => self::MARK.$key, array_keys($slots)), $slots);

        $pointed = static fn (array $node): array => ComponentNames::rename(ComponentNames::rename($node, $published), $slots);
        $filed = $components->snapshot();
        $responses = $held = [];
        foreach ($filed['responses'] as $slot => $response) {
            $key = $components->responseRenames()[$slot] ?? (string) $slot;
            $held[$key] = (string) $slot;
            $shared = $this->bundle->sharedResponse($key);
            $responses[$slot] = $shared === null ? $pointed($response) : ComponentNames::rename($shared, $slots);
        }
        $components->restore([...$filed, 'responses' => $responses]);

        $routes = array_values(array_filter($fragments, static fn (OperationFragment $fragment): bool => ! $fragment->webhook));

        return [[...array_map(
            static fn (OperationFragment $fragment): OperationFragment => self::withoutFound($fragment)->withRenamedComponents($published, [])->withRenamedComponents($slots + $marked, $held),
            $routes,
        ), ...$this->webhooksOf($this->bundle, $slots)], $this->bundle->diagnostics()];
    }

    private static function withoutFound(OperationFragment $fragment): OperationFragment
    {
        $operation = $fragment->operation->toArray();
        $operation['parameters'] = array_values(array_filter($operation['parameters'] ?? [], static fn (array $parameter): bool => $parameter['name'] !== self::FOUND));

        return $fragment->withOperation(Operation::fromArray($operation));
    }
}
