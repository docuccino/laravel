<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Closure;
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
    private ?ComponentRegistry $components = null;

    public function __construct(private readonly ?FactsBundle $bundle = null) {}

    /** What a build hands its generator: the one bound, if any is. */
    public static function assembling(): ?Closure
    {
        return app()->bound(self::class) ? app(self::class)->handle(...) : null;
    }

    /**
     * Every type of the build, asked once it is over, since only then is it settled what is published.
     *
     * @return array<string, array<string, mixed>>
     */
    public function written(): array
    {
        $problems = new ValueReader;
        $types = TypeFacts::of($this->components ?? new ComponentRegistry, $problems);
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
        $components->restore([...$components->snapshot(), 'schemas' => [], 'schemaIds' => [], 'schemaBases' => [], 'reservedIds' => []]);
        $slots = $this->bundle->fileTypes($components);

        $pointed = static fn (array $node): array => ComponentNames::rename(ComponentNames::rename($node, $published), $slots);
        $filed = $components->snapshot();
        $components->restore([...$filed, 'responses' => array_map($pointed, $filed['responses'])]);

        return array_map(
            static fn (OperationFragment $fragment): OperationFragment => $fragment->withRenamedComponents($published, [])->withRenamedComponents($slots, []),
            $fragments,
        );
    }
}
