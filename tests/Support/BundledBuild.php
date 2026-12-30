<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Closure;
use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Extensions\BuiltIn\AttributeOverridesExtension;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Config\DocumentConfigFactory;
use Docuccino\Laravel\Extensions\AttributeParametersExtension;
use Docuccino\Laravel\Extensions\AttributeRequestBodyExtension;
use Docuccino\Laravel\Extensions\AttributeSecurityExtension;
use Docuccino\Laravel\Extensions\PathParametersExtension;
use Docuccino\Laravel\Extensions\RecordedExamplesExtension;
use Docuccino\Laravel\Extensions\RequestHeadersExtension;
use Docuccino\Laravel\Extensions\SecurityExtension;
use Docuccino\Laravel\Extensions\SignedRouteParametersExtension;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Integrations\ApiResources\JsonApiParametersExtension;
use Docuccino\Laravel\Integrations\ApiResources\PaginatedResourceParametersExtension;
use Docuccino\Laravel\Integrations\FormRequest\CopiedInputParameters;
use Docuccino\Laravel\Integrations\FormRequest\ValidationRequestExtension;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateParametersExtension;
use Docuccino\Laravel\Integrations\LaravelActions\ActionValidationExtension;
use Docuccino\Laravel\Integrations\Passport\PassportSecurityExtension;
use Docuccino\Laravel\Integrations\Permission\PermissionExtension;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderParametersExtension;
use Docuccino\Laravel\Integrations\Sanctum\SanctumAbilitiesExtension;
use Docuccino\Laravel\Integrations\Sanctum\SanctumSecurityExtension;
use Docuccino\Laravel\Integrations\SpatieData\DataPartialsExtension;
use Docuccino\Laravel\Integrations\SpatieData\DataRequestExtension;
use Docuccino\Laravel\Integrations\TimacdonaldJsonApi\TimacdonaldJsonApiParametersExtension;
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
        [$types, $result] = self::types($build ?? static fn (): GenerationResult => generateDocument(key: $key), $key);

        return [$collector->bundle($types), self::outcome($result)];
    }

    /**
     * The types of one build, which are the same out of the cache or a worker, where {@see FactsCollector} sees nothing.
     *
     * @param  Closure(): GenerationResult  $build
     * @return array{array<string, array<string, mixed>>, GenerationResult}
     */
    public static function types(Closure $build, string $key = 'default'): array
    {
        $types = new BundledTypes(enumNaming: RepresentationPolicy::fromConfig(self::config($key)->representation)->enumNaming);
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
     * schema component come from one bundle. Taking the types or the answers out of it has to change them, or they
     * came from somewhere else.
     *
     * @param  Closure(): GenerationResult  $build
     * @param  list<string>  $finders  as {@see withoutFinders()} takes them
     * @param  bool  $hasTypes  whether the document publishes any schema component
     */
    public static function expectGolden(string $golden, Closure $build, array $finders = [], bool $hasTypes = true): void
    {
        [$json, $direct] = self::collect(build: $build);
        $direct = self::withoutFinders($direct, $finders);
        assertGolden($golden, $direct[0]);
        $emptied = json_decode($json);

        expect((array) $emptied->types !== [])->toBe($hasTypes)
            ->and(self::from($json, build: $build))->toBe($direct)
            ->and(self::from(self::withoutAnswers($json), build: $build)[0])->not->toBe($direct[0]);

        if ($hasTypes) {
            $emptied->types = new stdClass;
            expect(self::from((string) json_encode($emptied), build: $build, damaged: true)[0])->not->toBe($direct[0]);
        }
    }

    /** The same bundle with no fact about a response in it. */
    public static function withoutAnswers(string $json): string
    {
        $bundle = json_decode($json);
        foreach ($bundle->operations as $operation) {
            $operation->facts = array_values(array_filter($operation->facts, static fn (stdClass $fact): bool => $fact->fact !== 'error' && ! str_starts_with($fact->fact, 'response')));
        }

        return (string) json_encode($bundle, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * The same build, its schema components and what its facts state coming from the bundle's text and nowhere else.
     *
     * @param  (Closure(): GenerationResult)|null  $build
     * @return array{string, list<array<string, mixed>>}
     */
    public static function from(string $json, string $key = 'default', ?Closure $build = null, bool $damaged = false): array
    {
        $bundle = self::read($json, $key);
        expect($damaged ? [] : $bundle->problems())->toBe([]);
        self::standIn($bundle);

        return self::outcome($build === null ? generateDocument(key: $key) : $build());
    }

    /** The bundle, beside the settings of the document it is for. */
    public static function read(string $json, string $key): FactsBundle
    {
        $config = self::config($key);

        return FactsBundle::read($json, $config->documentSecurity(), RepresentationPolicy::fromConfig($config->representation)->enumNaming);
    }

    private static function config(string $key): DocumentConfig
    {
        return app(DocumentConfigFactory::class)->make($key, documentSettings($key));
    }

    /** The document a bundle in any state makes. */
    public static function publish(FactsBundle $bundle, string $key): string
    {
        self::standIn($bundle);
        $config = self::config($key);

        return (new UirEmitter)->emit(app(DocumentGenerator::class)->generate($config, app(TypeEngine::class), assembling: BundledTypes::assembling())->document);
    }

    /** Puts the stand-ins in the places of the extensions that find these facts, and of the components a build registers. */
    public static function standIn(FactsBundle $bundle): void
    {
        // Once for an application, however many bundles it is given.
        if (! app()->bound(BundledOmissions::class)) {
            app()->singleton(BundledOmissions::class);
            Docuccino::extend(BundledOmissions::class);
            Docuccino::extend(BundledResponsesExtension::class);
        }
        app()->instance(BundledTypes::class, new BundledTypes($bundle));
        app()->instance(BundledResponsesExtension::class, new BundledResponsesExtension($bundle));
        app()->instance(PathParametersExtension::class, new BundledPathExtension($bundle));
        app()->instance(AttributeParametersExtension::class, new BundledParametersExtension($bundle));
        foreach ([
            SignedRouteParametersExtension::class,
            JsonApiParametersExtension::class,
            JsonApiPaginateParametersExtension::class,
            DataPartialsExtension::class,
            TimacdonaldJsonApiParametersExtension::class,
            PaginatedResourceParametersExtension::class,
        ] as $extension) {
            app()->instance($extension, new BundledParametersExtension);
        }
        app()->instance(QueryBuilderParametersExtension::class, new BundledQueryBuilderExtension(app(QueryBuilderParametersExtension::class)));
        foreach ([ValidationRequestExtension::class, ActionValidationExtension::class, DataRequestExtension::class, CopiedInputParameters::class] as $extension) {
            app()->instance($extension, new BundledRequestExtension(app($extension)));
        }
        app()->instance(AttributeRequestBodyExtension::class, new BundledBodyExtension($bundle));
        app()->instance(RequestHeadersExtension::class, new BundledHeadersExtension($bundle));
        app()->instance(SecurityExtension::class, new BundledSecurityExtension($bundle));
        foreach ([AttributeSecurityExtension::class, PassportSecurityExtension::class, PermissionExtension::class, SanctumAbilitiesExtension::class, SanctumSecurityExtension::class] as $extension) {
            app()->instance($extension, new BundledSecurityExtension);
        }
        app()->instance(AttributeOverridesExtension::class, new BundledOverridesExtension($bundle));
        // Its share is stated with every other response, so one that states nothing takes its place.
        app()->instance(RecordedExamplesExtension::class, new BundledOverridesExtension);
    }

    /**
     * A build without the reports of the extensions a bundle takes the place of. What one could not read is not a
     * fact, so no bundle carries it; every report named has to have been made.
     *
     * @param  array{string, list<array<string, mixed>>}  $direct
     * @param  list<string>  $finders  each the code of their diagnostics, or how the message of one starts
     * @return array{string, list<array<string, mixed>>}
     */
    public static function withoutFinders(array $direct, array $finders): array
    {
        [$document, $diagnostics] = $direct;
        foreach ($finders as $finder) {
            $others = array_filter($diagnostics, static fn (array $diagnostic): bool => $diagnostic['code'] !== $finder && ! str_starts_with($diagnostic['message'], $finder));
            expect(count($others))->toBeLessThan(count($diagnostics));
            $diagnostics = array_values($others);
        }

        return [$document, $diagnostics];
    }

    /** @return array{string, list<array<string, mixed>>} */
    private static function outcome(GenerationResult $result): array
    {
        return [(new UirEmitter)->emit($result->document), diagnosticRecords($result->diagnostics)];
    }
}
