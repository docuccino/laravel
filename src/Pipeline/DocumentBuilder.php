<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Pipeline;

use Closure;
use Docuccino\Core\Config\ConfigFile;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\DiagnosticCollector;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Document\UirDocument;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Inference\ReportsBootFailure;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Overlay\InvalidOverlayException;
use Docuccino\Core\Overlay\OverlayDocument;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Core\Provenance\MessagePaths;
use Docuccino\Core\Provenance\RootRelativeSourcePathResolver;
use Docuccino\Core\Support\ConfiguredKeyword;
use Docuccino\Core\Support\ConfinedPath;
use Docuccino\Core\Support\Hydrate;
use Docuccino\Core\Support\YamlExpansion;
use Docuccino\Laravel\Config\BuildConfig;
use Docuccino\Laravel\Config\ConfiguredDocuments;
use Docuccino\Laravel\Config\ConfiguredFlags;
use Docuccino\Laravel\Config\ConfiguredKeywords;
use Docuccino\Laravel\Config\DocumentConfigFactory;
use Docuccino\Laravel\Engine\EngineConfigFile;
use Docuccino\Laravel\Engine\EnginePackage;
use Docuccino\Laravel\Engine\TypeEngineMode;
use Docuccino\Laravel\Registry\ConfigExtensions;
use Docuccino\Laravel\Support\Paths;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The one entry point every command and the runtime viewer share for turning the `documents` bag of
 * `docuccino.yaml` into a {@see GenerationResult}: resolves the
 * {@see DocumentConfig}, loads Overlay 1.0 files (a malformed one becomes a warning, not a fatal),
 * merges config extensions, and hands off to {@see DocumentGenerator}. Sharing it keeps
 * export/validate/diff/cache/viewer on an identical build path.
 *
 * @internal
 */
final class DocumentBuilder
{
    public function __construct(
        private readonly DocumentConfigFactory $configs,
        private readonly DocumentGenerator $generator,
        private readonly string $basePath,
        private readonly EnginePackage $engine = new EnginePackage,
        private readonly ConfiguredDocuments $documents = new ConfiguredDocuments,
    ) {}

    /**
     * The configured document keys, in config declaration order.
     *
     * @return list<string>
     */
    public function documentKeys(): array
    {
        return $this->documents->keys();
    }

    public function hasDocument(string $key): bool
    {
        return $this->documents->has($key);
    }

    public function config(string $key): DocumentConfig
    {
        // Asked through the TYPED reader first, for the report rather than for the value: these two are
        // published verbatim into the document, and YAML is free to read either as something else.
        // `version: 1.10` is the float 1.1, and a document that answered 1.0.0 instead without a word
        // would hand a different version number to whoever pins one. The defaults named here are the
        // ones {@see DocumentConfigFactory::resolveInfo()} actually falls back to, so the refusal and
        // the document cannot disagree about what was used instead.
        $values = $this->settings()->values();
        $values->string('documents.'.$key.'.info.title', DocumentConfig::DEFAULT_TITLE);
        $values->string('documents.'.$key.'.info.version', DocumentConfig::DEFAULT_VERSION);

        return $this->configs->make($key, $this->documents->raw($key), $this->onRouteError());
    }

    /**
     * Overlay-parse warnings are folded in alongside the pipeline's own diagnostics.
     *
     * @param  (Closure(UirDocument): void)|null  $meanwhile  {@see DocumentGenerator::generate()}
     */
    public function build(string $key, TypeEngine $engine, ?Closure $meanwhile = null): GenerationResult
    {
        $config = $this->config($key);
        [$overlays, $overlayDiagnostics] = $this->overlays($config);
        [$extensions, $extensionDiagnostics] = ConfigExtensions::read();
        $preDiagnostics = [
            // The switches outside every document — the master one, the fragment cache, the lint rules —
            // and the keyword settings beside them. Reported here because they are read at container
            // binds and inside a viewer request, where nothing can carry a report.
            ...ConfiguredFlags::forInstall(),
            ...ConfiguredKeywords::forInstall(),
            ...$this->engineDiagnostics(),
            ...$this->cachePathDiagnostics(),
            ...$this->descriptionFileDiagnostics($config),
            ...$extensionDiagnostics,
            ...$overlayDiagnostics,
        ];

        $result = $this->generator->generate($config, $engine, $extensions, $overlays, $meanwhile);

        $diagnostics = [
            // The configuration FILE itself: whether it was found and parsed, every setting whose type
            // it refused, and what is left in the framework config that nothing reads. First in the
            // list, because an unreadable file is why the rest of this is empty — and read AFTER the
            // build, because a setting is refused where it is READ. The lint bindings, the accept-list
            // and the fragment cache are all read while the build runs, so a report taken beforehand
            // was missing exactly the refusals the build itself provoked.
            ...$this->settings()->diagnostics(),
            ...$preDiagnostics,
            // The half of the inference report no one can read before the build: the engine boots on
            // the first question a route asks it, and a build that asks none never finds out.
            ...$this->bootFailureDiagnostics($engine),
        ];

        if ($diagnostics === []) {
            return $result;
        }

        return new GenerationResult($result->document, $this->sort([...$diagnostics, ...$result->diagnostics]), $result->schemaSources);
    }

    /**
     * The build's report on the state of inference it can read before generating, emitted once per
     * document ({@see bootFailureDiagnostics()} is the rest of it).
     *
     * A missing engine package is a WARNING, not info: the configured mode asked for inference and the
     * document quietly lost a whole tier of facts (recovered types, response shapes, thrown errors).
     * `mode: null` is an explicit opt-out, so it says nothing. An unrecognised mode — a typo, or one a
     * later version dropped — ran in-process instead of failing the build, which is worth saying out
     * loud; it is suppressed when the engine is absent, since which mode was asked for is then moot.
     * {@see engineConfigFileDiagnostics()} adds the last of it, and only where something was going to analyse.
     *
     * @return list<Diagnostic>
     */
    private function engineDiagnostics(): array
    {
        $mode = $this->settings()->engine()['mode'] ?? null;
        $analysing = $mode !== TypeEngineMode::Null->value;

        if ($analysing && ! $this->engine->installed()) {
            return [new Diagnostic(
                severity: Severity::Warning,
                code: 'engine.not-installed',
                message: 'The inference engine is not installed; documentation came from docblocks and attributes only.',
                help: sprintf(
                    'Install it where you generate: %s. Set DOCUCCINO_ENGINE=null to document without inference and silence this.',
                    EnginePackage::INSTALL_COMMAND,
                ),
            )];
        }

        $diagnostics = [];

        if (is_string($mode) && $mode !== '' && TypeEngineMode::tryFrom($mode) === null) {
            $diagnostics[] = new Diagnostic(
                severity: Severity::Warning,
                code: 'engine.mode-unknown',
                message: sprintf('Unknown engine mode "%s"; inference ran in-process.', $mode),
                help: sprintf(
                    'Valid modes are %s. Set DOCUCCINO_ENGINE=in-process to silence this.',
                    implode(', ', array_map(
                        static fn (TypeEngineMode $case): string => '"'.$case->value.'"',
                        TypeEngineMode::cases(),
                    )),
                ),
            );
        }

        return $analysing
            ? [...$diagnostics, ...$this->engineConfigFileDiagnostics()]
            : $diagnostics;
    }

    /**
     * What became of `info.description.file` — a configured path the pipeline never touches, because
     * {@see DocumentConfigFactory} reads it into the bag as contents at config time. That read has
     * three outcomes and had one voice: nothing. A refused path and an absent file are the same silence
     * as a description nobody configured, and the author is left with a document whose `info` has no
     * description and no reason why.
     *
     * The same two codes and severities the `#[Description(file: …)]` reader raises, because it is the
     * same fact with the same remedy — only the place to go and edit it differs, which is what the
     * config-facing half of {@see ConfinedPath}'s help sentences is for. Reported here rather than in
     * ConfigDiagnostics for the reason {@see engineConfigFileDiagnostics()} is: telling a refusal from an
     * absence needs the base path, and a document's own config bag does not carry one.
     *
     * @return list<Diagnostic>
     */
    private function descriptionFileDiagnostics(DocumentConfig $config): array
    {
        $path = Hydrate::map(Hydrate::map($config->raw['info'] ?? null)['description'] ?? null)['file'] ?? null;

        if (! is_string($path) || $path === '') {
            return [];
        }

        $resolved = ConfinedPath::resolve($this->basePath, $path);

        if ($resolved === null) {
            return [new Diagnostic(
                severity: Severity::Error,
                code: 'description-file.escapes-base-path',
                message: sprintf(
                    'info.description.file "%s" does not name a path inside the application and was rejected, so the document has no description.',
                    $path,
                ),
                help: ConfinedPath::CONFIG_FILE_ESCAPED_HELP,
            )];
        }

        if (@file_get_contents($resolved) !== false) {
            return [];
        }

        return [new Diagnostic(
            severity: Severity::Warning,
            code: 'description-file.missing',
            message: sprintf(
                'info.description.file "%s" could not be read, so the document has no description.',
                $path,
            ),
            help: ConfinedPath::CONFIG_FILE_MISSING_HELP,
        )];
    }

    /**
     * `cache.path` names a directory no filesystem call can accept, so the fragment cache is off.
     *
     * The one path key outside the per-document bag that a BUILD reads, so ConfigDiagnostics — which
     * only sees a document's own config — cannot report it, and this is the neighbouring channel that
     * can. Same code and same severity as the document keys: what the author did is identical, and so
     * is what it cost them.
     *
     * @return list<Diagnostic>
     */
    private function cachePathDiagnostics(): array
    {
        $configured = $this->settings()->raw('cache.path');

        if (! is_string($configured) || ConfinedPath::holdable($configured) !== null) {
            return [];
        }

        return [new Diagnostic(
            severity: Severity::Warning,
            code: 'config.path-rejected',
            message: sprintf(
                'cache.path contains a NUL byte, which no filesystem path can hold, so the fragment cache is off and every route was rebuilt — %s.',
                $configured,
            ),
            help: 'Write the path in single quotes, or escape the backslash — "\0" in a double-quoted PHP string is a NUL byte, not the two characters it looks like.',
        )];
    }

    /**
     * `engine.config` names a file that is not there, so the engine analysed without it.
     *
     * A WARNING, like a missing config extension and unlike a boot failure: nothing malfunctioned and
     * the document that got built is true, but the author configured analysis machinery the build
     * could not load, and everything their PHPStan extensions would have sharpened is silently vaguer
     * than they set it up to be. An error would refuse to ship a document that is honest; info would
     * bury a knob that changes every type the engine infers.
     *
     * @return list<Diagnostic>
     */
    private function engineConfigFileDiagnostics(): array
    {
        $engineConfig = $this->settings()->engine();
        $analyser = EngineConfigFile::path($engineConfig, $this->basePath);

        if ($analyser === null || is_file($analyser)) {
            return [];
        }

        $paths = new RootRelativeSourcePathResolver($this->basePath);

        return [new Diagnostic(
            severity: Severity::Warning,
            code: 'config.engine-config-missing',
            message: sprintf(
                'engine.config names %s, which does not exist — inference ran without it, so nothing that file registers shaped this document.',
                $paths->relative($analyser),
            ),
            help: sprintf(
                'Check the path in %s; it is read relative to the application base path. Remove the key to analyse with the engine\'s own configuration.',
                ConfigFile::NAME,
            ),
        )];
    }

    /**
     * The installed engine was asked to analyse and could not start. An ERROR, where an absent engine
     * is only a warning: absence is a shape an install can legitimately have, a boot failure is a
     * malfunction nobody chose, and `--fail-on=error` is how a pipeline refuses to ship a document
     * that quietly lost a whole tier of facts. The analyser's own words arrive with machine paths in
     * them, so they are relativised before ours are composed around them.
     *
     * @return list<Diagnostic>
     */
    private function bootFailureDiagnostics(TypeEngine $engine): array
    {
        $failure = $engine instanceof ReportsBootFailure ? $engine->bootFailure() : null;
        if ($failure === null) {
            return [];
        }

        $messages = new MessagePaths(new RootRelativeSourcePathResolver($this->basePath));

        return [new Diagnostic(
            severity: Severity::Error,
            code: 'engine.boot-failed',
            message: sprintf(
                'The inference engine could not start, so documentation came from docblocks and attributes only: %s',
                $messages->relative($failure),
            ),
            help: 'Generate from the project root in an environment the application boots in — the analyzer boots it the way an artisan command does — and check the engine package and its analyzer are installed at a supported version. Set DOCUCCINO_ENGINE=null to document without inference and silence this.',
        )];
    }

    /**
     * `on_route_error`, read as the closed set it is. Through the keyword reader rather than the typed
     * one, so a value it cannot use is reported ONCE, by the catalogue that knows the set, instead of
     * twice by two readers with two different pieces of advice.
     */
    private function onRouteError(): string
    {
        return ConfiguredKeyword::read(
            $this->settings()->all(),
            'on_route_error',
            DocumentConfig::ON_ROUTE_ERROR_DEFAULT,
            DocumentConfig::ON_ROUTE_ERRORS,
        )->keyword;
    }

    /**
     * The tool's own configuration, off the container so one command holds one parse of it — and so
     * every refusal any reader makes lands in the one list this build reports.
     */
    private function settings(): BuildConfig
    {
        return app(BuildConfig::class);
    }

    /**
     * @return array{0: list<OverlayDocument>, 1: list<Diagnostic>}
     */
    private function overlays(DocumentConfig $config): array
    {
        $overlays = [];
        $diagnostics = [];
        // The glob is absolute and the YAML parser names the file it choked on, so both halves of the
        // warning are machine paths until they go through the resolver.
        $paths = new RootRelativeSourcePathResolver($this->basePath);
        $messages = new MessagePaths($paths);

        foreach ($config->overlays as $pattern) {
            $files = glob(Paths::absolute($pattern, $this->basePath)) ?: [];
            // Overlays are applied in order and the later one wins, so the order is part of what they
            // MEAN — and glob(3) sorts by the machine's LC_COLLATE. Byte order, everywhere.
            sort($files, SORT_STRING);

            foreach ($files as $file) {
                try {
                    /** @var array<string, mixed> $parsed */
                    $parsed = (array) Yaml::parseFile($file);
                    $overlays[] = OverlayDocument::fromArray($parsed);
                    // Unparseable YAML and a well-formed file that isn't a valid Overlay 1.0 document
                    // are the same thing to a caller: one skipped overlay, one warning, build carries on.
                } catch (InvalidOverlayException|ParseException $exception) {
                    $diagnostics[] = new Diagnostic(
                        severity: Severity::Warning,
                        code: 'overlay.invalid',
                        message: sprintf(
                            'Skipped overlay %s: %s',
                            $paths->relative($file),
                            $exception instanceof ParseException && YamlExpansion::refused($exception) ? YamlExpansion::REASON : $messages->relative($exception->getMessage()),
                        ),
                    );
                }
            }
        }

        return [$overlays, $diagnostics];
    }

    /**
     * @param  list<Diagnostic>  $diagnostics
     * @return list<Diagnostic>
     */
    private function sort(array $diagnostics): array
    {
        $bag = new DiagnosticCollector;
        $bag->addAll($diagnostics);

        return $bag->sorted();
    }
}
