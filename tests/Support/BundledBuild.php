<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Closure;
use Docuccino\Core\Content\CompiledContent;
use Docuccino\Core\Content\ContentCompiler;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Links\ResponseLinkAssembly;
use Docuccino\Core\Lint\DocumentLint;
use Docuccino\Core\Pipeline\DocumentCompiler;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Core\Provenance\MessagePaths;
use Docuccino\Core\Versioning\ApiVersionTransformer;
use Docuccino\Core\Versioning\DeclaredVersions;
use Docuccino\Laravel\Config\BuildConfig;
use Docuccino\Laravel\Config\DocumentConfigFactory;
use Docuccino\Laravel\Facts\FactsWriter;
use Docuccino\Laravel\Pipeline\DocumentGenerator;
use Docuccino\Laravel\Registry\DefaultExtensions;
use Docuccino\Laravel\Registry\ExtensionRegistry;
use Docuccino\Laravel\Versioning\VersionChangeCollector;

/**
 * What core alone makes of the facts bundle of a build: its text, the document's settings and its content, and
 * nothing of the adapter or of the application. Every golden is held to it ({@see assertGolden()}).
 *
 * @phpstan-type Kept array{config: DocumentConfig, result: GenerationResult, fragments: list<OperationFragment>, components: ComponentRegistry, reported: list<Diagnostic>, extensions: list<class-string|object>, versions: array{declared: DeclaredVersions, diagnostics: list<Diagnostic>}|null}
 */
final class BundledBuild
{
    /** @var list<Kept> what the test built, in order */
    private array $built = [];

    /**
     * Builds a document as an application does, and keeps what its bundle is written from.
     *
     * @param  list<class-string|object>  $extensions  the application's own, and those of its packs
     */
    public static function generate(DocumentConfig $config, ?DocumentGenerator $generator = null, array $extensions = []): GenerationResult
    {
        $found = [];
        $result = ($generator ?? app(DocumentGenerator::class))->generate($config, app(TypeEngine::class), $extensions, assembling: static function (array $fragments, ComponentRegistry $components, array $reported) use (&$found): void {
            $found = ['fragments' => $fragments, 'components' => clone $components, 'reported' => $reported];
        });
        self::kept()->built[] = ['config' => $config, 'result' => $result, 'extensions' => $extensions, 'versions' => $config->declaresApiVersion() ? app(VersionChangeCollector::class)->declared($config) : null, ...$found];

        return $result;
    }

    /**
     * The bundle of a build, and its document and diagnostics.
     *
     * @param  (Closure(): mixed)|null  $build  the last document it builds is the one
     * @return array{string, array{string, list<array<string, mixed>>}}
     */
    public static function collect(string $key = 'default', ?Closure $build = null): array
    {
        $build === null ? generateDocument(key: $key) : $build();
        $kept = self::last();

        return [self::bundle($kept), self::outcome($kept['result'])];
    }

    /**
     * What core makes of a bundle's text with the settings of the document, as last built where it was.
     *
     * @return array{string, list<array<string, mixed>>}
     */
    public static function compiled(string $json, string $key = 'default'): array
    {
        $built = array_filter(self::kept()->built, static fn (array $kept): bool => $kept['config']->key === $key);

        return self::compile($json, end($built)['config'] ?? app(DocumentConfigFactory::class)->make($key, documentSettings($key)));
    }

    /** Holds the builds of a golden document to their bundles, or for a golden of another kind the last build. */
    public static function holdGolden(string $golden, string $published): void
    {
        $builds = str_ends_with($golden, '.uir.json')
            ? array_filter(self::kept()->built, static fn (array $kept): bool => (new UirEmitter)->emit($kept['result']->document) === $published)
            : array_slice(self::kept()->built, -1);
        expect(count($builds))->toBeGreaterThan(0, "Nothing holds {$golden} to a facts bundle: build it with generateDocument() or BundledBuild::generate().");
        array_map(self::hold(...), $builds);
    }

    /** Holds every build of a test to its bundle, and says how many there were. */
    public static function holdAll(): int
    {
        array_map(self::hold(...), self::kept()->built);

        return count(self::kept()->built);
    }

    /** Holds the last build to its bundle, bytes and diagnostics. */
    public static function holdLast(): void
    {
        self::hold(self::last());
    }

    /** @param  Kept  $kept */
    private static function hold(array $kept): void
    {
        expect(self::compile(self::bundle($kept), $kept['config']))->toBe(self::outcome($kept['result']));
    }

    /** @param  Kept  $kept */
    private static function bundle(array $kept): string
    {
        $problems = new ValueReader;
        $versions = $kept['versions'];
        $json = FactsWriter::write($kept['fragments'], $kept['components'], $kept['config'], app(MessagePaths::class), [...$kept['reported'], ...$versions['diagnostics'] ?? []], $problems, $versions['declared'] ?? null, app(ExtensionRegistry::class)->resolve(app(), DefaultExtensions::all($kept['config']), $kept['extensions'])->ownTransformers, app(BuildConfig::class)->section('lint'));
        expect($problems->problems())->toBe([]);

        return WrittenBundle::checked($json);
    }

    /** @return array{string, list<array<string, mixed>>} */
    private static function compile(string $json, DocumentConfig $config): array
    {
        $resolved = app(ExtensionRegistry::class)->resolve(app(), DefaultExtensions::all($config), []);
        // Of what the compiler brings itself, the application's own would be fed by the adapter.
        $ofCore = static fn (object $extension): bool => str_starts_with($extension::class, 'Docuccino\\Core\\')
            && ! $extension instanceof ApiVersionTransformer && ! $extension instanceof ResponseLinkAssembly && ! $extension instanceof DocumentLint;
        $collectors = array_values(array_filter($resolved->routeNoteCollectors, $ofCore));
        foreach ($collectors as $collector) {
            $collector->forget();
        }

        return self::outcome(app(DocumentCompiler::class)->compileBundle(
            $json,
            null,
            static fn (DocumentConfig $config): CompiledContent => app(ContentCompiler::class)->compile($config)[0],
            transformers: array_values(array_filter($resolved->documentTransformers, $ofCore)),
            collectors: $collectors,
        ));
    }

    /** @return array{string, list<array<string, mixed>>} */
    private static function outcome(GenerationResult $result): array
    {
        return [(new UirEmitter)->emit($result->document), diagnosticRecords($result->diagnostics)];
    }

    /** @return Kept */
    private static function last(): array
    {
        $built = self::kept()->built;

        return $built[count($built) - 1];
    }

    private static function kept(): self
    {
        app()->singletonIf(self::class);

        return app(self::class);
    }
}
