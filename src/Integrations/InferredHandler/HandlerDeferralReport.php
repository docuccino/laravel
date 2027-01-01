<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\InferredHandler;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Context\BuildFindings;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Context\RouteNotes;
use Docuccino\Core\Extensions\Contracts\BuildReporter;
use Docuccino\Core\Provenance\MessagePaths;
use Docuccino\Core\Provenance\RootRelativeSourcePathResolver;

/**
 * One warning per callback that couldn't fold a JSON response, or exception-map entry that couldn't be read, naming
 * it, the count and the first few exception types (design §6). The tier notes each on its route; one per (route ×
 * exception) would be hundreds of near-identical lines on a large application.
 *
 * A WARNING because of what it predicts, not because of how wrong the document is: where this fires and
 * the tier declines, the application's own renderer has demonstrably replaced the framework's body, so the
 * error is published with no `content` at all — and a contract test on a response that really does return
 * bytes fails against exactly that. A diagnostic whose consequence is a red build is not a notice.
 *
 * Framework delegation (a `return null`/void arm) is not noted: it's expected, not a fold failure, and the next tier
 * handles those exception types.
 */
final class HandlerDeferralReport implements BuildReporter
{
    /** The {@see RouteNotes} channel the tier writes its deferrals to. */
    public const string CHANNEL = 'inferred-handler.deferral';

    /** What sets a map entry's key apart from a renderer's; no callable label starts with a NUL. */
    private const string MAPPING = "\0map\0";

    /** How many exception FQCNs to name before summarising the rest as "(and N more)". */
    private const PREVIEW = 3;

    public function __construct(
        // A genuine closure render callback has no class, so the label the log keys by is the closure's
        // FILE — see {@see MessagePaths} for why that may not be published as it stands. Without a project
        // root the ladder still runs, so the fallback degrades rather than naming the machine.
        private readonly MessagePaths $messagePaths = new MessagePaths(new RootRelativeSourcePathResolver('')),
    ) {}

    /**
     * Note that a callback's JSON body could not be read for one exception type. Written wherever the
     * document ends up without the shape that callback renders — the tier declining outright, and the
     * widened answer that keeps the media type alone ({@see HandlerResponseBuilder}) — so the two spell
     * one note rather than two.
     */
    public static function record(RouteContext $context, string $renderer, string $exceptionFqcn): void
    {
        $context->notes()->record(self::CHANNEL, $renderer, $exceptionFqcn);
    }

    /** Note that an exception-map entry could not be read for one thrown type ({@see ExceptionMapTranslator}). */
    public static function recordMapping(RouteContext $context, string $entry, string $exceptionFqcn): void
    {
        $context->notes()->record(self::CHANNEL, self::MAPPING.$entry, $exceptionFqcn);
    }

    public function report(BuildFindings $found): array
    {
        $reports = [];
        foreach ($found->noted(self::CHANNEL) as $callback => $exceptions) {
            $isMapping = str_starts_with($callback, self::MAPPING);
            $count = count($exceptions);
            $preview = implode(', ', array_slice($exceptions, 0, self::PREVIEW));
            $more = $count > self::PREVIEW ? sprintf(' (and %d more)', $count - self::PREVIEW) : '';

            $label = $this->messagePaths->relative($isMapping ? substr($callback, strlen(self::MAPPING)) : $callback);

            $reports[] = $isMapping
                ? new Diagnostic(
                    severity: Severity::Warning,
                    code: 'inferred-handler.too-dynamic',
                    message: sprintf(
                        'The exception map entry %s could not be read for %d thrown exception type(s): %s%s; the server renders what that entry translates each one to, and the document states it only as far as this build could read it.',
                        $label,
                        $count,
                        $preview,
                        $more,
                    ),
                    help: 'Make the translation readable: return one `new` exception from each branch of the mapper, with a literal status where its constructor takes one (`new HttpException(402, …)`, not `$e->getCode()`), or map to a class that states its status itself. Or state the response yourself with #[Response(status: 402, type: ErrorPayload::class)] on the action — that corrects the document without silencing this warning.',
                )
                : new Diagnostic(
                    severity: Severity::Warning,
                    code: 'inferred-handler.too-dynamic',
                    message: sprintf(
                        // Not "defers to the next tier": where the media type folded and the body did not, the
                        // tier answers with the media type alone, so what every entry here has in common is
                        // the shape being missing rather than what the chain did about it.
                        'The exception handler %s could not fold a JSON response for %d exception type(s): %s%s; those errors are documented without the shape it renders.',
                        // Our words are composed around the scrubbed label, never through it: the exception
                        // FQCNs beside it are namespaces, and the count is a number.
                        $label,
                        $count,
                        $preview,
                        $more,
                    ),
                    help: 'Two remedies. Make the arm readable: return a JsonResponse — `response()->json(…)`, not a plain `response()`, a view or a redirect — with the payload written at that call site, and a literal integer status (`404`, not `$e->getCode()` or a ternary). The payload is what settles this: where only the status or the `Content-Type` folded, the response publishes that much and no shape, and this warning stands. Or state the response yourself with #[Response(status: 404, type: ErrorPayload::class)] on the action, which publishes the shape — it corrects the document without silencing this warning, and the warning keeps naming the callback.',
                );
        }

        return $reports;
    }
}
