<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Extensions\SignedRouteParametersExtension;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateParametersExtension;

/**
 * One document built twice: from the application, and from the facts of that build written as a bundle. A
 * build is compared as its bytes and its diagnostics together, because a fact that survived and lost its
 * report has not survived.
 */
final class BundledBuild
{
    /**
     * Builds a document, and writes the facts of that same build as a bundle.
     *
     * @return array{string, array{string, list<array<string, mixed>>}}
     */
    public static function collect(string $key = 'default'): array
    {
        $collector = new FactsCollector;
        Docuccino::extend($collector);
        $result = generateDocument(key: $key);

        return [$collector->bundle(), self::outcome($result)];
    }

    /**
     * The same build, the parameters its facts state coming from the bundle's text and nowhere else.
     *
     * @return array{string, list<array<string, mixed>>}
     */
    public static function from(string $json, string $key = 'default'): array
    {
        $bundle = FactsBundle::read($json);
        expect($bundle->problems())->toBe([]);
        self::standIn($bundle);

        return self::outcome(generateDocument(key: $key));
    }

    /** Puts the stand-ins in the places of the extensions that find these facts. */
    public static function standIn(FactsBundle $bundle): void
    {
        app()->instance(SignedRouteParametersExtension::class, new BundledParametersExtension($bundle));
        app()->instance(JsonApiPaginateParametersExtension::class, new BundledPaginationExtension($bundle));
    }

    /** @return array{string, list<array<string, mixed>>} */
    private static function outcome(GenerationResult $result): array
    {
        return [(new UirEmitter)->emit($result->document), diagnosticRecords($result->diagnostics)];
    }
}
