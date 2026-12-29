<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Closure;
use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Extensions\BuiltIn\AttributeOverridesExtension;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Config\DocumentConfigFactory;
use Docuccino\Laravel\Extensions\AttributeSecurityExtension;
use Docuccino\Laravel\Extensions\SecurityExtension;
use Docuccino\Laravel\Extensions\SignedRouteParametersExtension;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateParametersExtension;
use Docuccino\Laravel\Integrations\Passport\PassportSecurityExtension;
use Docuccino\Laravel\Integrations\Permission\PermissionExtension;
use Docuccino\Laravel\Integrations\Sanctum\SanctumAbilitiesExtension;
use Docuccino\Laravel\Integrations\Sanctum\SanctumSecurityExtension;
use Docuccino\Laravel\Pipeline\DocumentGenerator;
use stdClass;

/**
 * One document built twice: from the application, and from the facts and types of that build in one bundle. A
 * build is compared as its bytes and its diagnostics together, because a fact that survived and lost its
 * report has not survived.
 */
final class BundledBuild
{
    /**
     * Builds a document, and writes the facts and the types of that same build as a bundle.
     *
     * @param  (Closure(): GenerationResult)|null  $build  what builds it through `generateDocument()`, where that alone does not
     * @return array{string, array{string, list<array<string, mixed>>}}
     */
    public static function collect(string $key = 'default', ?Closure $build = null): array
    {
        $collector = new FactsCollector;
        Docuccino::extend($collector);
        Docuccino::extend(new FactsCollectorEnd($collector));
        [$types, $result] = self::types($build ?? static fn (): GenerationResult => generateDocument(key: $key));

        return [$collector->bundle($types), self::outcome($result)];
    }

    /**
     * The types of one build, which are the same out of the cache or a worker, where {@see FactsCollector} sees nothing.
     *
     * @param  Closure(): GenerationResult  $build
     * @return array{array<string, array<string, mixed>>, GenerationResult}
     */
    public static function types(Closure $build): array
    {
        $types = new BundledTypes;
        app()->instance(BundledTypes::class, $types);

        try {
            $result = $build();
        } finally {
            app()->forgetInstance(BundledTypes::class);
        }

        return [$types->written(), $result];
    }

    /**
     * Holds a build to its golden, and to the same bytes and diagnostics when its operations' facts and every
     * schema component come from one bundle. Taking the types out of it has to change them, or they came from
     * somewhere else.
     *
     * @param  Closure(): GenerationResult  $build
     */
    public static function expectGolden(string $golden, Closure $build): void
    {
        [$json, $direct] = self::collect(build: $build);
        assertGolden($golden, $direct[0]);
        $emptied = json_decode($json);

        expect((array) $emptied->types)->not->toBe([])
            ->and(self::from($json, build: $build))->toBe($direct);

        $emptied->types = new stdClass;
        expect(self::from((string) json_encode($emptied), build: $build)[0])->not->toBe($direct[0]);
    }

    /**
     * The same build, its schema components and what its facts state coming from the bundle's text and nowhere else.
     *
     * @param  (Closure(): GenerationResult)|null  $build
     * @return array{string, list<array<string, mixed>>}
     */
    public static function from(string $json, string $key = 'default', ?Closure $build = null): array
    {
        $bundle = self::read($json, $key);
        expect($bundle->problems())->toBe([]);
        self::standIn($bundle);

        return self::outcome($build === null ? generateDocument(key: $key) : $build());
    }

    /** The bundle, beside the settings of the document it is for. */
    public static function read(string $json, string $key): FactsBundle
    {
        return FactsBundle::read($json, app(DocumentConfigFactory::class)->make($key, documentSettings($key), 'skeleton')->documentSecurity());
    }

    /** The document a bundle in any state makes, under either setting for a route that fails. */
    public static function publish(FactsBundle $bundle, string $key, string $onRouteError = 'skeleton'): string
    {
        self::standIn($bundle);
        $config = app(DocumentConfigFactory::class)->make($key, documentSettings($key), $onRouteError);

        return (new UirEmitter)->emit(app(DocumentGenerator::class)->generate($config, app(TypeEngine::class), assembling: BundledTypes::assembling())->document);
    }

    /** Puts the stand-ins in the places of the extensions that find these facts, and of the components a build registers. */
    public static function standIn(FactsBundle $bundle): void
    {
        // Once for an application, however many bundles it is given.
        if (! app()->bound(BundledOmissions::class)) {
            app()->singleton(BundledOmissions::class);
            Docuccino::extend(BundledOmissions::class);
        }
        app()->instance(BundledTypes::class, new BundledTypes($bundle));
        app()->instance(SignedRouteParametersExtension::class, new BundledParametersExtension($bundle));
        app()->instance(JsonApiPaginateParametersExtension::class, new BundledPaginationExtension($bundle));
        app()->instance(SecurityExtension::class, new BundledSecurityExtension($bundle));
        foreach ([AttributeSecurityExtension::class, PassportSecurityExtension::class, PermissionExtension::class, SanctumAbilitiesExtension::class, SanctumSecurityExtension::class] as $extension) {
            app()->instance($extension, new BundledSecurityExtension);
        }
        app()->instance(AttributeOverridesExtension::class, new BundledOverridesExtension($bundle));
    }

    /** @return array{string, list<array<string, mixed>>} */
    private static function outcome(GenerationResult $result): array
    {
        return [(new UirEmitter)->emit($result->document), diagnosticRecords($result->diagnostics)];
    }
}
