<?php

declare(strict_types=1);

namespace Docuccino\Laravel;

use Closure;
use Composer\InstalledVersions;
use Docuccino\Core\Config\ConfigFile;
use Docuccino\Core\Content\ContentCompiler;
use Docuccino\Core\Examples\ExampleRedaction;
use Docuccino\Core\Examples\RecordedExampleAudit;
use Docuccino\Core\Extensions\BuiltIn\AttributeExamplesExtension;
use Docuccino\Core\Extensions\BuiltIn\AttributeOverridesExtension;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Links\RenamedMembers;
use Docuccino\Core\Lint\ExampleSchemaLint;
use Docuccino\Core\Lint\LintRuleOptions;
use Docuccino\Core\Lint\MissingDescriptionLint;
use Docuccino\Core\Lint\OperationIdStyleLint;
use Docuccino\Core\Lint\SensitiveFieldLint;
use Docuccino\Core\Lint\SensitiveFieldLintOptions;
use Docuccino\Core\Lint\UndocumentedTagLint;
use Docuccino\Core\Lint\UnpinnedRedirectLint;
use Docuccino\Core\Lint\VacuousUnionLint;
use Docuccino\Core\Pipeline\Assembler;
use Docuccino\Core\Pipeline\BuildWorkers;
use Docuccino\Core\Pipeline\DocumentCompiler;
use Docuccino\Core\Pipeline\FragmentCache;
use Docuccino\Core\Pipeline\TaskRunner;
use Docuccino\Core\Provenance\RootRelativeSourcePathResolver;
use Docuccino\Core\Provenance\SourcePathResolver;
use Docuccino\Core\Spec\UirSpec;
use Docuccino\Core\Support\ConfiguredFlag;
use Docuccino\Core\TypeGrammar\DeclaredTypeParser;
use Docuccino\Core\TypeGrammar\TypeStringParser;
use Docuccino\Laravel\Commands\CacheCommand;
use Docuccino\Laravel\Commands\ClearCommand;
use Docuccino\Laravel\Commands\CoverageCommand;
use Docuccino\Laravel\Commands\DiffCommand;
use Docuccino\Laravel\Commands\ExplainCommand;
use Docuccino\Laravel\Commands\ExportCommand;
use Docuccino\Laravel\Commands\InstallCommand;
use Docuccino\Laravel\Commands\ValidateCommand;
use Docuccino\Laravel\Commands\VersionChangesCommand;
use Docuccino\Laravel\Commands\WatchCommand;
use Docuccino\Laravel\Config\BuildConfig;
use Docuccino\Laravel\Config\ConfigPublisher;
use Docuccino\Laravel\Config\ConfigPublishers;
use Docuccino\Laravel\Config\ConfiguredDocuments;
use Docuccino\Laravel\Config\ConfiguredFlags;
use Docuccino\Laravel\Config\DocumentConfigFactory;
use Docuccino\Laravel\Config\LeakageOptions;
use Docuccino\Laravel\Config\LintSwitches;
use Docuccino\Laravel\Config\ViewerConfig;
use Docuccino\Laravel\Engine\ConsoleBuild;
use Docuccino\Laravel\Engine\ConsoleBuildWorkers;
use Docuccino\Laravel\Engine\EnginePackage;
use Docuccino\Laravel\Engine\TypeEngineFactory;
use Docuccino\Laravel\Extensions\RecordedExamplesExtension;
use Docuccino\Laravel\Http\DocsController;
use Docuccino\Laravel\Integrations\InferredHandler\ExceptionRenderers;
use Docuccino\Laravel\Integrations\InferredHandler\HandlerDeferralLog;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateConfig;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateConfigDigestContributor;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateParametersExtension;
use Docuccino\Laravel\Integrations\JsonApiPaginate\JsonApiPaginateResponsesExtension;
use Docuccino\Laravel\Integrations\Passport\PassportDigestContributor;
use Docuccino\Laravel\Integrations\Passport\PassportIntegration;
use Docuccino\Laravel\Integrations\Passport\PassportRuntime;
use Docuccino\Laravel\Integrations\Passport\PassportSecurityExtension;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderConfig;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderConfigDigestContributor;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderParametersExtension;
use Docuccino\Laravel\Integrations\Sanctum\SanctumSecurityExtension;
use Docuccino\Laravel\Integrations\SpatieData\DataClassReflector;
use Docuccino\Laravel\Integrations\SpatieData\DataSchema;
use Docuccino\Laravel\Integrations\SpatieData\DataValidationRules;
use Docuccino\Laravel\Integrations\SpatieData\ReadDate;
use Docuccino\Laravel\Integrations\SpatieData\SpatieDataDigestContributor;
use Docuccino\Laravel\Integrations\SpatieData\WrapResolver;
use Docuccino\Laravel\Integrations\SpatieData\WrittenDate;
use Docuccino\Laravel\Integrations\Support\DateWireFormat;
use Docuccino\Laravel\Links\DataColumns;
use Docuccino\Laravel\Packs\PackFiles;
use Docuccino\Laravel\Packs\PackLoader;
use Docuccino\Laravel\Pipeline\BuildFingerprint;
use Docuccino\Laravel\Pipeline\DocumentBuilder;
use Docuccino\Laravel\Pipeline\FragmentStore;
use Docuccino\Laravel\Registry\ExtensionRegistry;
use Docuccino\Laravel\Registry\IntegrationToggles;
use Docuccino\Laravel\Routing\LaravelRouteResolver;
use Docuccino\Laravel\Routing\ResolvedRouteIndex;
use Docuccino\Laravel\Routing\RouteSurvey;
use Docuccino\Laravel\Routing\VendorRoutePolicy;
use Docuccino\Laravel\Runtime\DocumentCache;
use Docuccino\Laravel\Support\GateDenial;
use Docuccino\Laravel\Support\GatePoliciesDigestContributor;
use Docuccino\Laravel\Support\LeakageDigestContributor;
use Docuccino\Laravel\Support\MiddlewareClasses;
use Docuccino\Laravel\Support\RouteAuthentication;
use Docuccino\Laravel\Support\SubclassAnswers;
use Docuccino\Laravel\Versioning\RenamedResponseMembers;
use Docuccino\Laravel\Versioning\Scaffold\ChangeStub;
use Docuccino\Laravel\Versioning\VersionChangeCollector;
use Docuccino\Laravel\Versioning\VersionChangeSource;
use Docuccino\Laravel\Watch\ArtisanBuildRunner;
use Docuccino\Laravel\Watch\BuildRunner;
use Docuccino\Laravel\Watch\BuildToken;
use Docuccino\Laravel\Watch\WatchSet;
use Docuccino\Laravel\Watch\WatchSignal;
use Docuccino\Laravel\Webhooks\WebhookCollector;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;
use Laravel\Passport\Scope;
use ReflectionClass;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Throwable;

/**
 * The adapter's service provider (spatie/laravel-package-tools): config, commands, the late-bound
 * {@see ExtensionRegistry} singleton behind the `Docuccino` facade, and the pipeline services with
 * their filesystem-path contextual bindings.
 *
 * Integrations may not import vendor classes (arch rule), so the provider is the one place that
 * reads a third-party package's own config or static runtime state and injects it — that's why the
 * bindings below look chatty.
 */
final class DocuccinoServiceProvider extends PackageServiceProvider
{
    /**
     * The released version of this package, published as `x-docuccino.generator.version` and keyed
     * into the fragment cache's tool version. Written by the release workflow, never by hand — see
     * RELEASING.md; the golden comparison normalises this one member, so a bump regenerates nothing.
     */
    public const string VERSION = '0.25.1';

    public function configurePackage(Package $package): void
    {
        $package
            ->name('docuccino')
            ->hasConfigFile()
            ->hasCommands([
                InstallCommand::class,
                ExportCommand::class,
                ValidateCommand::class,
                DiffCommand::class,
                CacheCommand::class,
                ClearCommand::class,
                WatchCommand::class,
                ExplainCommand::class,
                CoverageCommand::class,
                VersionChangesCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(ExtensionRegistry::class);

        // The tool's own configuration file, read once per build. Not `scoped`: the read is what every
        // document of one command shares, and a fresh read per document would report the same refusals
        // once per document. The project root is this application's base path, which is the one thing
        // core cannot work out for itself.
        $this->app->singleton(
            BuildConfig::class,
            static fn (Application $app): BuildConfig => new BuildConfig(ConfigFile::read($app->basePath())),
        );

        // Asked of the container on every read, never captured: the configuration may be rebound after a
        // reader of the document set was built.
        $this->app->bind(ConfiguredDocuments::class, static fn (): ConfiguredDocuments => new ConfiguredDocuments(
            static fn (): array => app(BuildConfig::class)->documents(),
        ));

        // The resolver reflects each route while filtering and stashes it here for the context builder
        // to read back O(1). Scoped, so both share one index per build and it resets between builds.
        $this->app->scoped(ResolvedRouteIndex::class);

        // The alias map the middleware readers resolve an entry's class through, read once per build
        // after the resolver has filled the router.
        $this->app->scoped(MiddlewareClasses::class);

        // Which middleware authenticates is the framework's answer plus each auth package's, and the
        // package's is its integration's to give: read per document, so a disabled one contributes none.
        // Scoped, since a build's packs add to it.
        $this->app->scoped(RouteAuthentication::class, static fn (Application $app): RouteAuthentication => new RouteAuthentication(
            $app->make(MiddlewareClasses::class),
            static fn (DocumentConfig $document): array => IntegrationToggles::authenticators($document),
        ));

        // Same deal: the inferred-handler tier writes response-fold deferrals, the summary transformer
        // drains them once per build.
        $this->app->scoped(HandlerDeferralLog::class);

        // Vendor-package controller routes are excluded by default (route:list --except-vendor
        // semantics); this is the boundary. The install command's route survey reads the same one, so
        // what it reports as documentable is what a build would actually document.
        $this->app->when([LaravelRouteResolver::class, RouteSurvey::class])
            ->needs(VendorRoutePolicy::class)
            ->give(fn (): VendorRoutePolicy => new VendorRoutePolicy($this->app->basePath('vendor')));

        // The implicit 403's reachability check and the digest that keys it both read the booted app's
        // Gate, and both are constructed while the extension set resolves — before an application that
        // replaced the framework's auth providers has necessarily bound one. So the Gate is resolved
        // when it is read, not when they are built, and an app without one degrades instead of failing.
        // The check also refuses to report a policy method it found in a package: the remedy it prints
        // is an edit, and an edit to somebody else's file is not one its reader can make.
        $this->app->bind(GateDenial::class, static function (Application $app): GateDenial {
            $vendor = new VendorRoutePolicy($app->basePath('vendor'));

            return new GateDenial($app->make(RouteAuthentication::class), self::gateResolver($app), $vendor->isVendorFile(...));
        });

        $this->app->bind(
            GatePoliciesDigestContributor::class,
            static fn (Application $app): GatePoliciesDigestContributor => new GatePoliciesDigestContributor(self::gateResolver($app)),
        );

        // What `docuccino:install` writes: the tool's own configuration at the project root first,
        // because that is the file an author edits, and the framework's own second — the same file,
        // from the same place, that `vendor:publish --tag=docuccino-config` writes.
        $this->app->bind(ConfigPublishers::class, fn (Application $app): ConfigPublishers => new ConfigPublishers([
            new ConfigPublisher(
                source: dirname(__DIR__).'/config/'.ConfigFile::NAME,
                target: $app->basePath(ConfigFile::NAME),
            ),
            new ConfigPublisher(
                source: dirname(__DIR__).'/config/docuccino.php',
                target: $app->configPath('docuccino.php'),
            ),
        ]));

        // Provenance `source.file` paths are relative to the app base path (design §4); the resolver
        // falls back to a composer-root walk for files outside it (the workbench).
        $this->app->bind(
            SourcePathResolver::class,
            fn (Application $app): SourcePathResolver => new RootRelativeSourcePathResolver($app->basePath()),
        );

        // What writes a declaration's type into the document asks for the reading, not for PHP's grammar.
        $this->app->bind(DeclaredTypeParser::class, TypeStringParser::class);
        $this->app->bind(SubclassAnswers::class, ExceptionRenderers::class);

        $this->app->when(DocumentConfigFactory::class)
            ->needs('$basePath')
            ->give(fn (): string => $this->app->basePath());

        $this->app->when(AttributeOverridesExtension::class)
            ->needs('$basePath')
            ->give(fn (): string => $this->app->basePath());

        // #[Example(file: …)] reads a project file, confined to the same base #[Description(file: …)] is.
        $this->app->when(AttributeExamplesExtension::class)
            ->needs('$basePath')
            ->give(fn (): string => $this->app->basePath());

        $this->app->when(TypeEngineFactory::class)
            ->needs('$basePath')
            ->give(fn (): string => $this->app->basePath());

        $this->app->when(TypeEngineFactory::class)
            ->needs('$tmpDir')
            ->give(fn (): string => $this->app->storagePath('docuccino'));

        // Resolved (not captured) so it reads the marker as it stands when the engine is built — which is
        // after one of our commands has marked it (StartsConsoleBuild), and never during a web request.
        $this->app->when(TypeEngineFactory::class)
            ->needs('$console')
            ->give(static fn (): bool => ConsoleBuild::active());

        // null = Laravel's default cache store.
        $this->app->when(DocumentCache::class)
            ->needs('$store')
            ->give(function (): ?string {
                $store = config('docuccino.cache.store');

                return is_string($store) ? $store : null;
            });

        $this->app->when(DocumentCompiler::class)
            ->needs('$generatorVersion')
            ->give(self::VERSION);

        // The forked workers a build may hand its work to — a console build's only. One set for the whole
        // run, so every part of it that starts a worker counts against the same limit.
        $this->app->scoped(BuildWorkers::class, static fn (Application $app): BuildWorkers => ConsoleBuildWorkers::for($app));

        // Core does the assembling; the generator metadata names this adapter. A second adapter would
        // bind its own name here.
        $this->app->when(Assembler::class)
            ->needs('$generatorName')
            ->give('docuccino/laravel');
        $this->app->when([Assembler::class, DocumentCompiler::class])
            ->needs(TaskRunner::class)
            ->give(BuildWorkers::class);

        // The OperationFragment cache (design §10): filesystem, off by default. The store resolves the
        // directory once for both the cache that writes it and the command that clears it.
        $this->app->bind(FragmentStore::class, function (Application $app): FragmentStore {
            $cache = $app->make(BuildConfig::class)->cache();
            $path = is_string($cache['path'] ?? null) ? $cache['path'] : $app->storagePath('docuccino/fragments');

            return new FragmentStore(
                enabled: ConfiguredFlag::read($cache, 'enabled', false)->on,
                path: str_starts_with($path, '/') ? $path : $app->basePath($path),
            );
        });

        $this->app->bind(FragmentCache::class, function (Application $app): FragmentCache {
            $store = $app->make(FragmentStore::class);

            return new FragmentCache(
                enabled: $store->enabled,
                path: $store->path,
                toolVersion: self::VERSION.self::sourceReference(),
                specVersion: UirSpec::VERSION,
                identityVersion: 'v1',
            );
        });

        // What that cache keys on beyond config and routes: the engine that resolved, its
        // output-shaping config, the app's locked dependencies, its class aliases and what it redirects with.
        $this->app->bind(BuildFingerprint::class, function (Application $app): BuildFingerprint {
            $engine = $app->make(BuildConfig::class)->engine();

            /** @var array<string, string> $aliases */
            $aliases = AliasLoader::getInstance()->getAliases();

            $responders = array_map(
                static fn (string $bound): string => get_debug_type(rescue(static fn (): mixed => $app->make($bound), report: false)),
                BuildFingerprint::RESPONDERS,
            );

            return new BuildFingerprint($engine, $app->basePath(), $app->make(EnginePackage::class), $aliases, $responders);
        });

        $this->app->bind(PackFiles::class, static fn (Application $app): PackFiles => new PackFiles($app->basePath(), self::vendorDir()));

        $this->app->bind(PackLoader::class, static fn (Application $app): PackLoader => new PackLoader(
            $app->make(PackFiles::class),
            self::installedVersion(...),
            static fn (): RouteAuthentication => $app->make(RouteAuthentication::class),
        ));

        $this->app->when(DocumentBuilder::class)
            ->needs('$basePath')
            ->give(fn (): string => $this->app->basePath());

        // `docuccino:watch`. The watch set reads the same fragment store a build writes, and the
        // engine bag is in because `engine.config` is a file a build reads and nothing else watches.
        $this->app->bind(WatchSet::class, function (Application $app): WatchSet {
            $engine = $app->make(BuildConfig::class)->engine();

            return new WatchSet(
                $app->make(DocumentBuilder::class),
                $app->make(FragmentStore::class),
                $app->basePath(),
                $engine,
                $app->make(PackFiles::class)->listedPaths($app->make(BuildConfig::class)->raw('packs')),
            );
        });

        $this->app->when(BuildToken::class)
            ->needs('$basePath')
            ->give(fn (): string => $this->app->basePath());

        // Under storage/, so it is already gitignored and already absent from a deployed release —
        // the reload endpoint exists only where a watch session put one here.
        $this->app->when(WatchSignal::class)
            ->needs('$path')
            ->give(fn (): string => $this->app->storagePath('docuccino/watch'));

        $this->app->bind(
            BuildRunner::class,
            fn (Application $app): BuildRunner => new ArtisanBuildRunner($app->basePath('artisan')),
        );

        $this->app->when(ContentCompiler::class)
            ->needs('$basePath')
            ->give(fn (): string => $this->app->basePath());

        $this->app->when(WebhookCollector::class)
            ->needs('$basePath')
            ->give(fn (): string => $this->app->basePath());

        $this->app->bind(VersionChangeSource::class, VersionChangeCollector::class);
        $this->app->bind(RenamedMembers::class, RenamedResponseMembers::class);
        $this->app->when(VersionChangeCollector::class)
            ->needs('$basePath')
            ->give(fn (): string => $this->app->basePath());

        // The data-leakage lint itself is framework-agnostic core; the adapter just maps
        // the `lint.leakage` bag onto its options.
        $this->app->bind(SensitiveFieldLint::class, static fn (): SensitiveFieldLint => new SensitiveFieldLint(
            LeakageOptions::fromConfig(self::leakageConfig()),
        ));

        // Recorded examples read the same heuristics table, minus its off switch: turning a report off
        // is not a request to publish credentials.
        $this->app->bind(ExampleRedaction::class, static fn (): ExampleRedaction => new ExampleRedaction(self::redactionOptions()));

        // …and the contributor that keys the fragment cache on them reads the SAME options, so what is
        // digested is what the redaction decides on.
        $this->app->bind(LeakageDigestContributor::class, static fn (): LeakageDigestContributor => new LeakageDigestContributor(self::redactionOptions()));

        $this->app->when([RecordedExampleAudit::class, RecordedExamplesExtension::class])
            ->needs('$basePath')
            ->give(fn (): string => $this->app->basePath());

        // The completeness lints share one options shape, so they share one reader; each is core, and
        // the adapter only maps its `lint.<key>` bag onto it.
        $this->app->bind(MissingDescriptionLint::class, static fn (): MissingDescriptionLint => new MissingDescriptionLint(self::lintRule('descriptions')));
        $this->app->bind(OperationIdStyleLint::class, static fn (): OperationIdStyleLint => new OperationIdStyleLint(self::lintRule('operation_ids')));
        $this->app->bind(UndocumentedTagLint::class, static fn (): UndocumentedTagLint => new UndocumentedTagLint(self::lintRule('tags')));
        $this->app->bind(VacuousUnionLint::class, static fn (): VacuousUnionLint => new VacuousUnionLint(self::lintRule('vacuous_union')));
        $this->app->bind(ExampleSchemaLint::class, static fn (): ExampleSchemaLint => new ExampleSchemaLint(self::lintRule('examples')));
        $this->app->bind(UnpinnedRedirectLint::class, static fn (): UnpinnedRedirectLint => new UnpinnedRedirectLint(self::lintRule('unpinned_redirect')));

        // json-api-paginate's parameter names and sizes are renamable in its own config; an absent bag
        // falls back to defaults plus an info diagnostic. Its response envelope (pagination mode) and
        // the cache's environment digest read the same bag, hence the three bindings.
        $this->app->bind(JsonApiPaginateParametersExtension::class, static function (): JsonApiPaginateParametersExtension {
            /** @var array<string, mixed> $config */
            $config = (array) config('json-api-paginate', []);

            return new JsonApiPaginateParametersExtension(JsonApiPaginateConfig::fromArray($config));
        });

        $this->app->bind(JsonApiPaginateResponsesExtension::class, static function (): JsonApiPaginateResponsesExtension {
            /** @var array<string, mixed> $config */
            $config = (array) config('json-api-paginate', []);

            return new JsonApiPaginateResponsesExtension(JsonApiPaginateConfig::fromArray($config));
        });

        $this->app->bind(JsonApiPaginateConfigDigestContributor::class, static function (): JsonApiPaginateConfigDigestContributor {
            /** @var array<string, mixed> $config */
            $config = (array) config('json-api-paginate', []);

            return new JsonApiPaginateConfigDigestContributor(JsonApiPaginateConfig::fromArray($config));
        });

        // Likewise query-builder: filter/sort/include/fields are renamable, and its digest contributor
        // keys the fragment cache on the same names + strict mode.
        $this->app->bind(QueryBuilderParametersExtension::class, static function (Application $app): QueryBuilderParametersExtension {
            /** @var array<string, mixed> $config */
            $config = (array) config('query-builder', []);
            // That integration picks its own extra trace roots off an action's type hints, so it needs the
            // same vendor boundary the route filter uses to refuse a package-shipped builder subclass.
            $vendor = new VendorRoutePolicy($app->basePath('vendor'));

            return new QueryBuilderParametersExtension(
                QueryBuilderConfig::fromInstalled($config, self::installedVersion('spatie/laravel-query-builder')),
                isVendorFile: $vendor->isVendorFile(...),
            );
        });

        $this->app->bind(QueryBuilderConfigDigestContributor::class, static function (): QueryBuilderConfigDigestContributor {
            /** @var array<string, mixed> $config */
            $config = (array) config('query-builder', []);

            return new QueryBuilderConfigDigestContributor(QueryBuilderConfig::fromInstalled($config, self::installedVersion('spatie/laravel-query-builder')));
        });

        // Passport's oauth2 scheme (and the cache digest below) need facts that only live on the
        // vendor class: the scope catalogue and which grants are enabled. Which guard an entry names is
        // read by class through the alias map.
        $this->app->bind(PassportSecurityExtension::class, function (Application $app): PassportSecurityExtension {
            /** @var Repository $config */
            $config = $app->make('config');

            $authentication = new RouteAuthentication($app->make(MiddlewareClasses::class));

            return new PassportSecurityExtension($config, $authentication->guardArguments(...), self::passportRuntime());
        });

        // Sanctum's stateful mode needs the route to authenticate a user: the framework's authenticators
        // and the document's pattern, by class through the alias map. A package's token middleware is
        // not a session guard, so the integrations' own authenticators are left out.
        $this->app->bind(SanctumSecurityExtension::class, static function (Application $app): SanctumSecurityExtension {
            $authentication = new RouteAuthentication($app->make(MiddlewareClasses::class));
            /** @var Repository $config */
            $config = $app->make('config');

            return new SanctumSecurityExtension(
                static fn (RouteContext $context): bool => $authentication->refusal($context) !== null,
                $authentication->guardArguments(...),
                $config,
            );
        });

        $this->app->bind(PassportDigestContributor::class, function (Application $app): PassportDigestContributor {
            /** @var Repository $config */
            $config = $app->make('config');

            return new PassportDigestContributor($config, self::passportRuntime());
        });

        // spatie-data's globals shape output too: the name-mapping strategy (a whole-class default
        // rename), the response wrap key and the date format. One configured reflector is shared by
        // every spatie-data extension through the container.
        $this->app->bind(DataClassReflector::class, static function (): DataClassReflector {
            return new DataClassReflector(
                globalInputMapper: self::stringConfig('data.name_mapping_strategy.input'),
                globalOutputMapper: self::stringConfig('data.name_mapping_strategy.output'),
                classMapFirst: version_compare(self::installedVersion('spatie/laravel-data') ?? '4.24', '4.24', '>='),
            );
        });

        $this->app->bind(DataSchema::class, function (Application $app): DataSchema {
            return new DataSchema(
                reflector: $app->make(DataClassReflector::class),
                dateFormat: self::dataOutputDateFormat(),
                wrap: new WrapResolver(self::stringConfig('data.wrap')),
                transformers: self::dataClassMap('data.transformers', WrittenDate::DEFAULT_TRANSFORMERS),
            );
        });

        // A response link's Data half reads laravel-data as the app configured it: the names, the envelope,
        // and what may stand between a model's column and the wire.
        $this->app->bind(DataColumns::class, function (Application $app): DataColumns {
            return new DataColumns(
                reflector: $app->make(DataClassReflector::class),
                wrap: new WrapResolver(self::stringConfig('data.wrap')),
                normalizers: SpatieDataDigestContributor::normalizers(config('data.normalizers')),
                castTypes: array_keys(self::dataClassMap('data.casts', [])),
                transformerTypes: array_keys(self::dataClassMap('data.transformers', [])),
            );
        });

        $this->app->bind(DataValidationRules::class, function (Application $app): DataValidationRules {
            return new DataValidationRules(
                reflector: $app->make(DataClassReflector::class),
                dateFormat: self::dataDateFormat(),
                casts: self::dataClassMap('data.casts', ReadDate::DEFAULT_CASTS),
            );
        });

        // Resolved from the container so tests (and users) can swap in a stub or the NullTypeEngine;
        // otherwise built from config, degrading to null on boot failure. Deferred, because commands
        // method-inject a TypeEngine and a fully cached build never asks it anything (LazyTypeEngine).
        $this->app->bind(TypeEngine::class, static function (Application $app): TypeEngine {
            $config = $app->make(BuildConfig::class)->engine();

            return $app->make(TypeEngineFactory::class)->deferred($config);
        });
    }

    /**
     * The installed source reference of this package (a commit hash for a dev/path checkout), for the
     * fragment cache's tool version ONLY — never for the generator version, which names a release and
     * would otherwise publish a commit hash to whoever reads the document.
     * The app's `composer.lock` already keys the cache, so a released upgrade invalidates fragments;
     * a checkout of Docuccino's own source does not appear there at all, and that is the maintainer's
     * dev loop. Empty when Composer's runtime API can't answer, which is back to keying on the version
     * alone.
     */
    private static function sourceReference(): string
    {
        if (! class_exists(InstalledVersions::class)) {
            return '';
        }

        try {
            $reference = InstalledVersions::getReference('docuccino/laravel');
        } catch (Throwable) {
            return '';
        }

        return is_string($reference) ? '@'.$reference : '';
    }

    /**
     * The booted app's Gate, asked for only when somebody reads it. Both gate readers are built while
     * the extension set resolves, and an app that replaced the framework's auth providers has none to
     * give — an answer of null, not a build that throws.
     *
     * @return Closure(): ?GateContract
     */
    private static function gateResolver(Application $app): Closure
    {
        return static function () use ($app): ?GateContract {
            try {
                return $app->make(GateContract::class);
            } catch (Throwable) {
                return null;
            }
        };
    }

    /** The vendor directory composer loads this application from, or null where composer does not say. */
    private static function vendorDir(): ?string
    {
        return class_exists(InstalledVersions::class)
            ? dirname((string) (new ReflectionClass(InstalledVersions::class))->getFileName(), 2)
            : null;
    }

    /**
     * A package's installed version, off Composer's runtime API. No extra cache
     * keying: the app's composer.lock is already in {@see BuildFingerprint}, so an upgrade retires
     * warm fragments on its own.
     */
    private static function installedVersion(string $package): ?string
    {
        if (! class_exists(InstalledVersions::class)) {
            return null;
        }

        try {
            return InstalledVersions::getVersion($package);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The app's spatie-data date format, or the list of them laravel-data's cast tries in turn.
     *
     * @return string|list<string>
     */
    private static function dataDateFormat(): string|array
    {
        $format = config('data.date_format');

        return is_array($format) ? array_values(array_filter($format, is_string(...))) : self::stringConfig('data.date_format') ?? DateWireFormat::DEFAULT_FORMAT;
    }

    /** The format laravel-data's date transformer writes by default: `data.date_format`, or its first entry. */
    private static function dataOutputDateFormat(): string
    {
        $format = config('data.date_format');
        $first = is_array($format) ? reset($format) : $format;

        return is_string($first) && $first !== '' ? $first : DateWireFormat::DEFAULT_FORMAT;
    }

    /**
     * The app's `data.transformers` or `data.casts`, in order, or laravel-data's shipped date entry where it
     * is unset.
     *
     * @param  array<string, string>  $default
     * @return array<string, string>
     */
    private static function dataClassMap(string $key, array $default): array
    {
        $configured = config($key);
        if (! is_array($configured)) {
            return $default;
        }

        return array_filter($configured, static fn (mixed $transformer, int|string $transformable): bool => is_string($transformable) && is_string($transformer), ARRAY_FILTER_USE_BOTH);
    }

    /** A non-empty string config value, or null when unset/blank. */
    private static function stringConfig(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The leakage options every reader that must not honour the off switch shares — the redaction that
     * decides whether a recorded example publishes, and {@see LeakageDigestContributor}, which keys the
     * fragment cache on that decision. One expression, because two of them could disagree about the
     * switch and only the cache would notice.
     */
    private static function redactionOptions(): SensitiveFieldLintOptions
    {
        return LeakageOptions::fromConfig(self::leakageConfig(), honourSwitch: false);
    }

    /**
     * @return array<string, mixed>
     */
    private static function leakageConfig(): array
    {
        return app(BuildConfig::class)->section('lint.leakage');
    }

    /**
     * One `lint.<key>` bag as rule options. The rule's own answer when the key is absent
     * comes from {@see LintSwitches::DEFAULTS}, so a config file predating the rule keeps
     * whatever shipped with it.
     *
     * @param  key-of<LintSwitches::DEFAULTS>  $key
     */
    private static function lintRule(string $key): LintRuleOptions
    {
        $rule = app(BuildConfig::class)->section('lint.'.$key);
        $allow = is_array($rule['allow'] ?? null) ? array_values(array_filter($rule['allow'], 'is_string')) : [];

        return new LintRuleOptions(
            enabled: LintSwitches::enabled($key, $rule),
            allow: $allow,
        );
    }

    /**
     * Passport's scope catalogue and enabled grants — empty when Passport isn't installed, which is
     * why the `class_exists` guard has to come first.
     */
    private static function passportRuntime(): PassportRuntime
    {
        if (! class_exists(PassportIntegration::PASSPORT)) {
            return new PassportRuntime;
        }

        $scopes = [];
        foreach (Passport::scopes() as $scope) {
            $entry = self::passportScopeEntry($scope);
            if ($entry !== null) {
                $scopes[$entry[0]] = $entry[1];
            }
        }

        return new PassportRuntime(
            $scopes,
            Passport::$passwordGrantEnabled === true,
            Passport::$implicitGrantEnabled === true,
        );
    }

    /**
     * One scope catalogue entry as `[id, description]`, or null for anything else. Takes `mixed` on
     * purpose: Passport 13 types `Passport::scopes()` as a `Scope` collection while 12 leaves the
     * element type open, so the narrowing has to be meaningful under both.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function passportScopeEntry(mixed $scope): ?array
    {
        return $scope instanceof Scope ? [$scope->id, $scope->description] : null;
    }

    /**
     * Registers the runtime viewer routes for each document with a `viewer.route`: the HTML page, its
     * `.json` spec, the active driver's assets, and the reload channel `docuccino:watch` refreshes an
     * open page through. Access control lives in {@see DocsController} (a `viewer.gate` ability, else
     * local env only; reload additionally 404s with no watch session running), which is why the asset
     * route is one pattern rather than one per driver — the driver is chosen late, from a registry
     * that is not readable at boot, and the names it serves are its own allow-list.
     */
    public function packageBooted(): void
    {
        // The BUILD configuration, joining the framework config `hasConfigFile()` already put under
        // this tag. Both of them, because the tag names the package's configuration and the package's
        // configuration is two files: on its own, `config/docuccino.php` hands an author viewer wiring
        // and a cache store and nothing that shapes a document, and the whole way to discover the
        // build surface is to read the shipped file. `docuccino:install` writes these same two targets
        // ({@see ConfigPublishers}); two writers with two different answers to "what is the
        // configuration" is the drift this line exists to avoid.
        //
        // Ahead of the off-switch on purpose: publishing a config file is how an application turns
        // that switch back on, so it cannot be a thing the switch takes away.
        $this->publishes(
            [dirname(__DIR__).'/config/'.ConfigFile::NAME => $this->app->basePath(ConfigFile::NAME)],
            'docuccino-config',
        );

        // The scaffold template, publishable the way every other publishable file in Laravel is. Not on
        // `docuccino:install`: that command runs once and idempotently, while editing a stub is a
        // repeatable act somebody takes when they want their own — so it rides `vendor:publish`, which
        // is where an author already looks, exactly as `--tag=docuccino-config` does for the config.
        $this->publishes(
            [ChangeStub::packaged() => $this->app->basePath(ChangeStub::PUBLISHED_DIRECTORY.'/'.ChangeStub::NAME)],
            'docuccino-stubs',
        );

        // Master off-switch: no runtime endpoints exist at all when it's off.
        if (! ConfiguredFlags::enabled()) {
            return;
        }

        // The framework's config, not `docuccino.yaml`: this runs on EVERY application boot, and a
        // boot that had to parse a project file to decide whether to register a route would fail on a
        // file somebody is halfway through editing. Boot therefore knows nothing about which documents
        // the build defines — {@see ConfigSplit} is what reports a viewer naming one that is gone.
        foreach (ViewerConfig::all() as $key => $viewer) {
            $route = $viewer['route'] ?? null;
            if (! is_string($route) || $route === '') {
                continue;
            }

            $base = '/'.ltrim($route, '/');
            $middleware = self::viewerMiddleware($viewer);

            Route::get($base, [DocsController::class, 'show'])->middleware($middleware)->defaults('document', $key);
            Route::get($base.'.json', [DocsController::class, 'spec'])->middleware($middleware)->defaults('document', $key);
            Route::get($base.'/assets/{asset}.js', [DocsController::class, 'asset'])
                ->middleware($middleware)
                ->where('asset', '[A-Za-z0-9_-]+')
                ->defaults('document', $key);
            Route::get($base.'/reload', [DocsController::class, 'reload'])->middleware($middleware)->defaults('document', $key);
        }
    }

    /**
     * A document's `viewer.middleware`, defaulting to `['web', 'throttle:60,1']` so the spec endpoint
     * is session-scoped and rate limited out of the box. Beware: if the app's `web` group resolves a
     * domain or tenant, these domain-less routes will 404 — configure a narrower stack.
     *
     * @param  array<array-key, mixed>  $viewer
     * @return list<string>
     */
    private static function viewerMiddleware(array $viewer): array
    {
        $configured = $viewer['middleware'] ?? null;
        if (! is_array($configured)) {
            return ['web', 'throttle:60,1'];
        }

        return array_values(array_filter($configured, 'is_string'));
    }
}
