<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Commands;

use Docuccino\Core\Diagnostics\AcceptedCodes;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\DiagnosticCollector;
use Docuccino\Core\Diagnostics\DiagnosticDocs;
use Docuccino\Core\Packs\PackStatus;
use Docuccino\Laravel\Config\AcceptedDiagnostics;
use Docuccino\Laravel\Support\TerminalText;
use Illuminate\Console\Command;

/**
 * Prints a document's diagnostics grouped by route signature, relying on the order
 * {@see DiagnosticCollector} already imposes so console output is byte-stable across runs.
 *
 * A producer states the truth and this decides how to show it, so every value lifted out of the
 * application goes through {@see TerminalText} on the way out.
 *
 * The CLI is the primary channel a diagnostic reaches its author on, so a diagnostic's `help` — the
 * "what to change" half — is printed here alongside the message rather than left to `toArray()`.
 *
 * A diagnostic `diagnostics.accept` covers prints exactly as any other does ({@see AcceptedCodes}),
 * marked `accepted` and counted in a closing line.
 *
 * @mixin Command
 */
trait RendersDiagnostics
{
    /**
     * Every diagnostic this run printed, in the order it printed them — what {@see FailsOnSeverity}
     * gates on, and what it measures a stale acceptance against.
     *
     * Recording happens here rather than at each call site because printing and gating are one act:
     * a report the reader was shown that the floor could not see is a `--fail-on` that lies about its
     * own floor, and `diagnostics.accept` marks such a report accepted while accepting nothing.
     *
     * @var list<Diagnostic>
     */
    private array $printed = [];

    /** @var array<string, true> Codes whose reference link this run has already shown. */
    private array $linkedCodes = [];

    /**
     * @param  list<Diagnostic>  $diagnostics
     */
    protected function renderDiagnostics(string $document, array $diagnostics): void
    {
        $this->printed = [...$this->printed, ...$diagnostics];

        if ($diagnostics === []) {
            return;
        }

        $accepted = AcceptedDiagnostics::read();

        $this->newLine();
        $this->line(sprintf('<comment>Diagnostics for %s:</comment>', TerminalText::of($document)));

        $current = "\0";
        foreach ($diagnostics as $diagnostic) {
            $group = $diagnostic->routeSignature ?? '(document)';
            if ($group !== $current) {
                $current = $group;
                $this->line('  '.TerminalText::of($group));
            }

            $this->line(sprintf(
                '    [%s%s] %s: %s',
                $diagnostic->severity->value,
                $accepted->accepts($diagnostic) ? ', accepted' : '',
                TerminalText::of($diagnostic->code),
                TerminalText::of($diagnostic->message),
            ));

            $this->renderHelp($diagnostic->help);
            $this->renderReference($diagnostic->code);
        }

        $this->renderAccepted($accepted->tally($diagnostics));
    }

    /**
     * Which packs spoke in this build, said here because the document never says it.
     *
     * @param  list<PackStatus>  $packs
     */
    protected function renderPacks(string $document, array $packs): void
    {
        foreach ($packs as $pack) {
            $this->line(TerminalText::of(sprintf(
                $pack->skipped === null ? '%s: applied pack %s (%s).' : '%s: skipped pack %s (%s): %s.',
                $document,
                $pack->name,
                $pack->label,
                (string) $pack->skipped,
            )));
        }
    }

    /**
     * Every diagnostic this run printed, which is the set `--fail-on` reads ({@see $printed}). Printing
     * is the widest net there is, so an acceptance entry nothing here matches is one nothing reported.
     *
     * @return list<Diagnostic>
     */
    protected function printedDiagnostics(): array
    {
        return $this->printed;
    }

    /**
     * What acceptance quieted here, so the list stays visible in the output it is quieting — a
     * suppression nobody reads is the one that outlives what it was for.
     *
     * @param  array<string, int>  $tally  by code, so the line reads the same on every run
     */
    private function renderAccepted(array $tally): void
    {
        if ($tally === []) {
            return;
        }

        $codes = [];
        foreach ($tally as $code => $count) {
            $codes[] = sprintf('%s (%d)', TerminalText::of((string) $code), $count);
        }

        $this->line(sprintf('  <fg=gray>Accepted, so --fail-on ignores them: %s</>', implode(', ', $codes)));
    }

    /**
     * Where the code is written up, under its first appearance only. A build that reports one code two
     * hundred times has one link to follow, not two hundred: the line is worth its place because it is
     * proportional to the codes a reader actually met, never to how loudly they fired.
     *
     * The only unguttered line at this indent, which is what makes it ours: see {@see renderHelp()}.
     */
    private function renderReference(string $code): void
    {
        if (isset($this->linkedCodes[$code])) {
            return;
        }

        $this->linkedCodes[$code] = true;

        $this->line(sprintf('      <fg=gray>%s</>', DiagnosticDocs::urlFor($code)));
    }

    /**
     * The "what to change" half, under the line it belongs to and dimmer than it, so codes still scan
     * down the left edge.
     *
     * Help is the one value here allowed to carry line breaks: they become layout rather than the escape
     * {@see TerminalText} would otherwise show. So a line of it is the one line in this output whose
     * SHAPE an application chooses, and every one of them is guttered — indented past any diagnostic
     * line, and marked past the reference line beneath it, which sits at the same indent and colour.
     * The marker goes on the application's lines rather than on ours for the reason it has to: content
     * can reproduce a marker we put on our own line, and cannot remove one we put on theirs.
     */
    private function renderHelp(?string $help): void
    {
        if ($help === null || trim($help) === '') {
            return;
        }

        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $help)) as $line) {
            $line = rtrim($line);

            $this->line($line === '' ? '' : sprintf('      <fg=gray>- %s</>', TerminalText::of($line)));
        }
    }
}
