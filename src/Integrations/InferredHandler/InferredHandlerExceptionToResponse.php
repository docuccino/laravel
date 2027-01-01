<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\InferredHandler;

use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\ExceptionToResponse;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Integrations\Support\AppRenderedErrors;

/**
 * The flagship tier of the error-response chain (design §6): documents the app's real error shapes by
 * analysing the code that actually renders each exception. Resolution order per thrown exception is
 * `Handler::render()`'s ({@see ExceptionRenderers}), a renderer that only returns null looked past.
 *
 * The recovered `JsonResponse<payload, status>` becomes the documented response, under the name the
 * render path declared with `#[ErrorComponent]` where one did. A body too dynamic to fold raises one
 * `inferred-handler.too-dynamic` warning whether or not the tier still answers, and defers to the next
 * tier (framework defaults) only where nothing else folded ({@see HandlerResponseBuilder}). Ordered
 * FIRST so ground truth beats anything a document declares about its errors in the abstract — a mapper
 * that must beat it says so with an order of its own. Handler files join the route's fragment-cache deps.
 */
#[ExtensionOrder(priority: Priorities::FIRST)]
final class InferredHandlerExceptionToResponse implements ExceptionToResponse
{
    public const PRODUCER = 'integration:inferred-handler';

    public function __construct(private readonly ExceptionRenderers $renderers) {}

    public function supports(ThrownException $exception, RouteContext $context): bool
    {
        return $exception->response !== null || $this->renderers->of($exception->exceptionFqcn) !== [];
    }

    public function producer(): string
    {
        return self::PRODUCER;
    }

    public function toResponse(
        ThrownException $exception,
        RouteContext $context,
        ComponentRegistry $components,
    ): ?ResponseDraft {
        // A `render()` added to a parent, or `Responsable` implemented up the chain, decides whether
        // this tier claims the exception. Recorded before the decline, so "no handler" goes stale too.
        $context->recordDependencyFiles(DeclarationFiles::of($exception->exceptionFqcn));

        $candidates = $this->renderers->of($exception->exceptionFqcn, $exception->isExactClass);
        foreach ($candidates as $index => $callable) {
            $analysis = $context->engine->analyzeCallable($callable);
            // Cache soundness (design §10): editing the handler, or any helper its response is built through,
            // must invalidate this route's fragment.
            $context->recordDependencyFiles($analysis->dependencyFiles);
            HandlerResponseBuilder::reportIllegalNames($analysis, $context, $components);

            $response = HandlerResponseBuilder::build(
                $analysis,
                $context,
                Contribution::integration('inferred-handler'),
                $exception,
                $callable->target(),
            );
            if ($response !== null) {
                return $response;
            }

            // A renderer that only hands back null is looked past, as `Handler::render()` looks past it.
            $delegates = HandlerResponseBuilder::isDelegation($analysis);
            if ($delegates) {
                continue;
            }

            // Declined, so the chain moves on — and the two notes below are both messages to what comes next.
            // The gate says the APPLICATION renders this exception and this build could not read what it
            // renders it to, which is exactly the question the tiers behind ask before publishing a body of
            // the framework's ({@see AppRenderedErrors}); recording it where the tier ANSWERED would write a
            // fact nothing can read, since no later tier is asked about an exception already answered for.
            // A framework delegation (`return null`/void arm) is neither: the framework really does render
            // those, so the gate stays open and the deferral goes unnoted. An analysis that recovered no
            // return at all refutes nothing either, though it is still a fold that failed.
            if ($analysis->returns !== []) {
                AppRenderedErrors::record($context, $exception->exceptionFqcn, $callable->target());
            }

            // The deferral is noted per callback for one summary diagnostic at build. The note goes on the
            // ROUTE and not into the log the summary reads: it has to ride this route's fragment, or a warm
            // build comes back without the summary a cold one publishes ({@see HandlerDeferralReport}).
            HandlerDeferralReport::record($context, $callable->target(), $exception->exceptionFqcn);

            return null;
        }

        // Past every renderer, an exception carrying a response is sent as that response, as
        // `Handler::render()` sends an `HttpResponseException`'s: read as a renderer's return is.
        $carried = $exception->response;

        return $carried === null ? null : HandlerResponseBuilder::build(
            new ActionAnalysis(returns: [$carried]),
            $context,
            Contribution::integration('inferred-handler'),
            $exception,
            $carried->location->file.'::closure@'.$carried->location->line,
        );
    }
}
