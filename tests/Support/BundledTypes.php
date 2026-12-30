<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Closure;
use Docuccino\Core\Document\Operation;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Laravel\Facts\TypeFacts;

/**
 * Stands between building the operations and assembling them, for {@see BundledBuild}: it puts the types of a
 * bundle in the place of every schema component the build registered, or with no bundle keeps the build's own.
 */
final class BundledTypes
{
    /** No component's name can start so. */
    private const string MARK = 'bundle:';

    /** The parameter that keeps what the build answered until the names are settled, and is then taken away. */
    public const string FOUND = 'bundle:found';

    private ?ComponentRegistry $components = null;

    /** @param  string  $enumNaming  how the document spells the names of an enum */
    public function __construct(private readonly ?FactsBundle $bundle = null, private readonly string $enumNaming = RepresentationPolicy::DEFAULT_ENUM_NAMING) {}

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
        $types = TypeFacts::of($this->components ?? new ComponentRegistry, $problems, $this->enumNaming);
        expect($problems->problems())->toBe([]);

        return $types;
    }

    /**
     * @param  list<OperationFragment>  $fragments
     * @return list<OperationFragment>
     */
    private function handle(array $fragments, ComponentRegistry $components): array
    {
        $this->components = $components;
        if ($this->bundle === null) {
            return $fragments;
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

        return array_map(
            static fn (OperationFragment $fragment): OperationFragment => self::withoutFound($fragment)->withRenamedComponents($published, [])->withRenamedComponents($slots + $marked, $held),
            $fragments,
        );
    }

    private static function withoutFound(OperationFragment $fragment): OperationFragment
    {
        $operation = $fragment->operation->toArray();
        $operation['parameters'] = array_values(array_filter($operation['parameters'] ?? [], static fn (array $parameter): bool => $parameter['name'] !== self::FOUND));

        return $fragment->withOperation(Operation::fromArray($operation));
    }
}
