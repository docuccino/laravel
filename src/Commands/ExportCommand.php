<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Commands;

use Closure;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Document\UirDocument;
use Docuccino\Core\Emit\EmitOptions;
use Docuccino\Core\Emit\EmitReport;
use Docuccino\Core\Emit\EmitResult;
use Docuccino\Core\Emit\Formats;
use Docuccino\Core\Emit\ProvenanceLevel;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\ExportTarget;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\BuildWorkers;
use Docuccino\Core\Support\AtomicFile;
use Docuccino\Core\Support\Directory;
use Docuccino\Laravel\Config\DocumentEmitOptions;
use Docuccino\Laravel\Config\ExportDiagnostics;
use Docuccino\Laravel\Config\UnusableRouteFilterException;
use Docuccino\Laravel\Pipeline\DocumentBuilder;
use Docuccino\Laravel\Support\Paths;
use Docuccino\Laravel\Support\TerminalText;
use Illuminate\Console\Command;

/**
 * Builds a document (or every document) and writes each of its configured export targets. Diagnostics
 * print grouped by route; the exit code honours `--fail-on`.
 *
 * One build, many artifacts: analysis is the expensive half, so emitting three formats costs one
 * analysis and three emits rather than three runs of everything.
 *
 * `--format`/`--out` REPLACE the configured target list for the run rather than filtering it — asking
 * for a 3.0 file must produce one whether or not a 3.0 target happens to be configured.
 *
 * Every value this prints comes from outside — an option as it was typed, a format id and a path out
 * of `docuccino.yaml`, a document key — so all of it goes out through {@see TerminalText}. The
 * diagnostics half is already covered where it is rendered ({@see RendersDiagnostics}); these are the
 * lines this command writes itself.
 */
final class ExportCommand extends Command
{
    use FailsOnSeverity;
    use GuardsEnabled;
    use IteratesDocuments;
    use RefusesUnreadConfig;
    use RendersDiagnostics;
    use StartsConsoleBuild;
    use StringOptions;

    protected $signature = 'docuccino:export
        {document? : The configured document key (defaults to every document)}
        {--format= : openapi-3.2 | openapi-3.1 | openapi-3.0 | full | postman | arazzo — writes this one format instead of the configured targets}
        {--out= : Output path (defaults to the matching target, else the document export path)}
        {--fail-on=none : none | error | warning | info | hint — the quietest severity that still makes the command exit non-zero}
        {--provenance=winners : none | winners | full — how much provenance a --format=full artifact keeps}
        {--drop-ids : Omit the flat x-docuccino-id member OpenAPI output carries by default (the artifact then diffs by method + path)}
        {--yaml : Emit YAML instead of JSON}
        {--memory-limit= : Raise the PHP memory limit for inference (e.g. 2G)}';

    protected $description = 'Generate and export API documentation from your routes.';

    public function handle(DocumentBuilder $builder, TypeEngine $engine, BuildWorkers $workers): int
    {
        if ($this->abortIfDisabled() || $this->abortIfConfigUnread()) {
            return self::FAILURE;
        }

        if (! $this->validateRouteFilters($builder) || ! $this->validateOptions($builder) || ! $this->validateTargets($builder)) {
            return self::FAILURE;
        }

        $exit = $this->forEachDocument($builder, function (string $key) use ($builder, $engine, $workers): int {
            // The artifacts are written while the document is checked against its schema, since an artifact
            // is written whatever that check says.
            $written = false;
            $result = $builder->build($key, $engine, function (UirDocument $document) use ($builder, $key, $workers, &$written): void {
                $written = $this->writeTargets($builder->config($key), $document, $workers);
            });

            $this->renderPacks($key, $result->packs);
            $this->renderDiagnostics($key, $this->withAcceptanceNotes($result->diagnostics));

            return $written ? self::SUCCESS : self::FAILURE;
        });

        $this->reportStaleAcceptances();

        return $this->withSeverityGate($exit);
    }

    /**
     * A configured route filter that cannot be applied, checked before anything else reads the config.
     * The refusal is thrown where the filter is resolved, so every later check would meet it first and
     * as a stack trace; rendered here it reads as the config error it is, and nothing is written.
     */
    private function validateRouteFilters(DocumentBuilder $builder): bool
    {
        $only = $this->argument('document');
        $ok = true;

        foreach ($builder->documentKeys() as $key) {
            if (is_string($only) && $key !== $only) {
                continue;
            }

            try {
                $builder->config($key);
            } catch (UnusableRouteFilterException $refusal) {
                $this->renderDiagnostics($key, [$refusal->diagnostic]);
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * CLI-input problems: the user's own typing, so plain messages rather than diagnostic codes.
     * Every one of them errors out rather than coercing — an option that quietly means something else
     * than what was typed ships the wrong artifact, or none of the gate that was asked for.
     */
    private function validateOptions(DocumentBuilder $builder): bool
    {
        if (! $this->validateFailOn()) {
            return false;
        }

        // A typo errors out rather than falling back to OpenAPI 3.2 and shipping the wrong artifact.
        $format = $this->stringOption('format');
        if ($format !== null && ! Formats::supports($format)) {
            $this->error(sprintf(
                'Unknown --format "%s"; expected one of: %s.%s',
                TerminalText::of($format),
                implode(', ', Formats::ids()),
                Formats::replacementHint($format),
            ));

            return false;
        }

        if ($format !== null && $this->option('yaml') === true && ! Formats::serialisesYaml($format)) {
            $this->error(sprintf('--yaml cannot be used with --format=%s, which has no YAML serialisation.', TerminalText::of($format)));

            return false;
        }

        $provenance = $this->stringOption('provenance');
        if ($provenance !== null && ProvenanceLevel::tryFrom($provenance) === null) {
            $this->error(sprintf(
                'Unknown --provenance "%s"; expected one of: %s.',
                TerminalText::of($provenance),
                implode(', ', array_map(static fn (ProvenanceLevel $level): string => $level->value, ProvenanceLevel::cases())),
            ));

            return false;
        }

        return $this->validateOut($builder);
    }

    /** The two ways one `--out` path would have to hold several artifacts at once. */
    private function validateOut(DocumentBuilder $builder): bool
    {
        if ($this->stringOption('out') === null) {
            return true;
        }

        $only = $this->argument('document');

        // Several documents — later ones would clobber earlier ones.
        if (! is_string($only) && count($builder->documentKeys()) > 1) {
            $this->error('--out cannot be used when exporting multiple documents; pass a document argument or configure per-document export.path.');

            return false;
        }

        // Several formats: without --format the run writes EVERY configured target, so each emit would
        // land on the same path and only the last format would survive it.
        if ($this->stringOption('format') !== null) {
            return true;
        }

        foreach ($builder->documentKeys() as $key) {
            if (is_string($only) && $key !== $only) {
                continue;
            }

            $targets = $builder->config($key)->exportTargets();
            if (count($targets) > 1) {
                $this->error(sprintf(
                    '--out needs --format: documents.%s configures %d export targets (%s), and one path cannot hold them all — only the last format written would survive. Pass --format to pick one, or drop --out to write each target to its configured path.',
                    TerminalText::of($key),
                    count($targets),
                    implode(', ', array_map(static fn (ExportTarget $target): string => TerminalText::of($target->format), $targets)),
                ));

                return false;
            }
        }

        return true;
    }

    /**
     * Config problems, checked across EVERY document before the first build: a broken target list means
     * nothing sensible can be written, and finding that out after a full analysis wastes the expensive
     * half of the run.
     */
    private function validateTargets(DocumentBuilder $builder): bool
    {
        $only = $this->argument('document');
        $fatal = false;
        /** @var array<string, string> $claimed */
        $claimed = [];

        foreach ($builder->documentKeys() as $key) {
            if (is_string($only) && $key !== $only) {
                continue;
            }

            $config = $builder->config($key);
            $diagnostics = ExportDiagnostics::for($config);

            foreach ($this->targets($config) as $target) {
                $absolute = Paths::absolute($target->path, base_path());
                $owner = $claimed[$absolute] ?? null;

                if ($owner !== null && $owner !== $key) {
                    $diagnostics[] = new Diagnostic(
                        severity: Severity::Error,
                        code: 'config.export-path-collision',
                        message: sprintf("documents.%s writes '%s', which document '%s' already writes — one of them would clobber the other.", $key, $target->path, $owner),
                    );
                }

                $claimed[$absolute] = $owner ?? $key;
            }

            if ($diagnostics !== []) {
                $this->renderDiagnostics($key, $diagnostics);
                $fatal = $fatal || ExportDiagnostics::fatal($diagnostics);
            }
        }

        return ! $fatal;
    }

    /**
     * The run's targets: the CLI override when one is given, else what the document configured.
     *
     * The override's path is looked up BY FORMAT rather than by position, so which file
     * `--format=openapi-3.1` lands in never depends on how the target list happens to be ordered.
     *
     * @return list<ExportTarget>
     */
    private function targets(DocumentConfig $config): array
    {
        $format = $this->stringOption('format');
        if ($format === null) {
            return $config->exportTargets();
        }

        $out = $this->stringOption('out');
        if ($out !== null) {
            return [new ExportTarget($format, $out)];
        }

        foreach ($config->exportTargets() as $target) {
            if ($target->format === $format) {
                return [$target];
            }
        }

        return [new ExportTarget($format, $config->exportPath())];
    }

    /**
     * Writes and reports every target for one document in the order listed, every emit started before the first
     * write so they can run side by side ({@see BuildWorkers::later()}). False when any write failed.
     */
    private function writeTargets(DocumentConfig $config, UirDocument $document, BuildWorkers $workers): bool
    {
        $targets = $this->targets($config);
        $emits = array_map(
            fn (ExportTarget $target): Closure => $workers->later(
                fn (): array => self::carried(Formats::emit($target->format, $document, $this->emitOptions($target, $config))),
            ),
            $targets,
        );

        $ok = true;
        foreach ($targets as $index => $target) {
            $ok = $this->write($target, self::arrived($emits[$index]())) && $ok;
            // Let go once written, so this process holds one artifact at a time, as emitting them in turn did.
            unset($emits[$index]);
        }

        return $ok;
    }

    /**
     * An emit as the data that crosses back from a worker: the bytes exactly, and the report.
     *
     * @return array{string, list<array<string, mixed>>}
     */
    private static function carried(EmitResult $result): array
    {
        return [$result->output, $result->report->toArray()];
    }

    /** @param  array{string, list<array<string, mixed>>}  $carried */
    private static function arrived(array $carried): EmitResult
    {
        return new EmitResult($carried[0], new EmitReport(array_map(Diagnostic::fromArray(...), $carried[1])));
    }

    private function write(ExportTarget $target, EmitResult $result): bool
    {
        $path = Paths::absolute($this->stringOption('out') ?? $target->path, base_path());

        // An emitter that produced nothing is one whose format has no empty form — an Arazzo
        // description must carry a workflow, and a document that declares none has nothing to say in
        // it. Writing the zero bytes would TRUNCATE a committed artifact and report success, so the
        // file is left exactly as it was and the emitter's own report says why.
        //
        // Judged on the bytes rather than on the format: any emitter that can legitimately produce
        // nothing inherits this, which is the half a per-format check would have missed.
        if ($result->output === '') {
            $this->line(sprintf('<fg=gray>Wrote nothing for %s (%s) — see below.</>', TerminalText::of($path), TerminalText::of($target->format)));
            $this->renderDiagnostics($target->format, $this->withAcceptanceNotes($result->report->diagnostics));

            return ! $result->report->hasError();
        }

        $directory = dirname($path);
        if (! Directory::ensure($directory)) {
            $this->error(sprintf('Could not create %s.', TerminalText::of($directory)));

            return false;
        }

        // Atomic for the reason {@see AtomicFile} gives: `docuccino:watch` re-exports on every save.
        if (! AtomicFile::write($path, $result->output)) {
            $this->error(sprintf('Could not write %s.', TerminalText::of($path)));

            return false;
        }

        $this->info(sprintf('Wrote %s (%s).', TerminalText::of($path), TerminalText::of($target->format)));

        // A downlevel drops or approximates things; say so rather than shipping a quieter contract.
        // Printed like any other report, so `--fail-on` reads it and `diagnostics.accept` quiets it:
        // what an artifact loses on the way out is a fact about the contract being shipped, and a
        // reader who asked to fail on warnings asked about that one too.
        $this->renderDiagnostics($target->format, $this->withAcceptanceNotes($result->report->diagnostics));

        // An emitter reports an ERROR only for a defect of OURS — a file that is not a valid document
        // of the format it claims — so the run fails at `--fail-on=none`, below the floor's reach, the
        // way `docuccino:validate` treats both halves. Everything quieter is the gate's.
        return ! $result->report->hasError();
    }

    /**
     * What this run writes $target with: the bare-export options ({@see DocumentEmitOptions::canonical()})
     * with every flag laid over them. Each of the three settings canonical states is overwritten here
     * unconditionally, so what starting from it buys is the document's own say plus a base a fourth
     * setting cannot fall out of — that a bare run writes the same bytes `docuccino:validate` checks
     * and the contract assertions compare against follows from the flags' own defaults, and is proved
     * by the executed byte comparison in `ArtifactSoundnessReachTest`.
     */
    private function emitOptions(ExportTarget $target, DocumentConfig $config): EmitOptions
    {
        // `--yaml` is the single-target override's say; a configured target states it in its own path.
        $yaml = $this->option('yaml') === true || $target->yaml();

        return DocumentEmitOptions::canonical($config, $target)
            ->withYaml($yaml && Formats::serialisesYaml($target->format))
            ->withProvenance($this->provenanceLevel())
            ->withKeepIds($this->option('drop-ids') !== true);
    }

    private function provenanceLevel(): ProvenanceLevel
    {
        // Validated up front, so the fallback is only ever the unset flag's default.
        return ProvenanceLevel::tryFrom($this->stringOption('provenance') ?? '') ?? ProvenanceLevel::Winners;
    }
}
