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
use Docuccino\Core\Pipeline\DocumentCompiler;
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
use Docuccino\Laravel\Links\ResponseLinkFacts;
use Docuccino\Laravel\Pipeline\DocumentGenerator;
use Docuccino\Laravel\Registry\DefaultExtensions;
use Docuccino\Laravel\Registry\ExtensionRegistry;
use stdClass;

/**
 * One document built twice: from the application, and from what that build found, in one bundle. A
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
        [, $result, $kept] = self::types($build ?? static fn (): GenerationResult => generateDocument(key: $key), $key);

        return [$collector->bundle($kept), self::outcome($result)];
    }

    /**
     * The types of one build, which are the same out of the cache or a worker, where {@see FactsCollector} sees nothing.
     *
     * @param  Closure(): GenerationResult  $build
     * @return array{array<string, array<string, mixed>>, GenerationResult, BundledTypes}
     */
    public static function types(Closure $build, string $key = 'default'): array
    {
        $types = new BundledTypes(null, $key, RepresentationPolicy::fromConfig(self::config($key)->representation));
        app()->instance(BundledTypes::class, $types);

        try {
            $result = $build();
        } finally {
            app()->forgetInstance(BundledTypes::class);
        }

        return [$types->written(), $result, $types];
    }

    /**
     * Holds a build to its golden, and to the same bytes and diagnostics when its operations' facts and every
     * schema component come from one bundle. Taking the types or the answers out of it has to change them, or they
     * came from somewhere else.
     *
     * @param  Closure(): GenerationResult  $build
     * @param  bool  $hasTypes  whether the document publishes any schema component
     */
    public static function expectGolden(string $golden, Closure $build, bool $hasTypes = true): void
    {
        [$json, $direct] = self::collect(build: $build);
        assertGolden($golden, $direct[0]);
        $emptied = json_decode($json);

        expect((array) $emptied->types !== [])->toBe($hasTypes)
            ->and(self::from($json, build: $build))->toBe($direct)
            ->and(self::from(self::withoutAnswers($json), build: $build)[0])->not->toBe($direct[0]);

        // A bundle does not have what the adapter only reports once the document is assembled.
        $reported = array_filter($direct[1], static fn (array $diagnostic): bool => $diagnostic['code'] !== 'inferred-handler.too-dynamic');
        expect(self::compiled($json))->toBe([$direct[0], array_values($reported)]);

        if ($hasTypes) {
            $emptied->types = new stdClass;
            expect(self::from((string) json_encode($emptied), build: $build, damaged: true)[0])->not->toBe($direct[0]);
        }
    }

    /**
     * What core makes of the bundle's text with the settings and the transformers of the document, no route looked at.
     *
     * @return array{string, list<array<string, mixed>>}
     */
    public static function compiled(string $json, string $key = 'default'): array
    {
        $config = self::config($key);
        $resolved = app(ExtensionRegistry::class)->resolve(app(), DefaultExtensions::all($config), []);
        foreach ($resolved->routeNoteCollectors as $collector) {
            $collector->forget();
        }

        return self::outcome(app(DocumentCompiler::class)->compileBundle($json, $config, transformers: $resolved->documentTransformers, collectors: $resolved->routeNoteCollectors));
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
        self::standIn($bundle, $key);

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
        self::standIn($bundle, $key);
        $config = self::config($key);

        return (new UirEmitter)->emit(app(DocumentGenerator::class)->generate($config, app(TypeEngine::class), assembling: BundledTypes::assembling())->document);
    }

    /** Puts the stand-ins in the places of the extensions that find these facts, and of the components a build registers. */
    public static function standIn(FactsBundle $bundle, string $key = 'default'): void
    {
        // Once for an application, however many bundles it is given.
        if (! app()->bound(BundledOmissions::class)) {
            app()->singleton(BundledOmissions::class);
            Docuccino::extend(BundledOmissions::class);
            Docuccino::extend(BundledResponsesExtension::class);
        }
        app()->instance(BundledTypes::class, new BundledTypes($bundle, $key, RepresentationPolicy::fromConfig(self::config($key)->representation)));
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
        app()->instance(ResponseLinkFacts::class, new BundledLinksExtension($bundle));
        app()->instance(RequestHeadersExtension::class, new BundledHeadersExtension($bundle));
        app()->instance(SecurityExtension::class, new BundledSecurityExtension($bundle));
        foreach ([AttributeSecurityExtension::class, PassportSecurityExtension::class, PermissionExtension::class, SanctumAbilitiesExtension::class, SanctumSecurityExtension::class] as $extension) {
            app()->instance($extension, new BundledSecurityExtension);
        }
        app()->instance(AttributeOverridesExtension::class, new BundledOverridesExtension($bundle));
        // Its share is stated with every other response, so one that states nothing takes its place.
        app()->instance(RecordedExamplesExtension::class, new BundledOverridesExtension);
    }

    /** @return array{string, list<array<string, mixed>>} */
    private static function outcome(GenerationResult $result): array
    {
        return [(new UirEmitter)->emit($result->document), diagnosticRecords($result->diagnostics)];
    }
}
