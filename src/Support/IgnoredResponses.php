<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Support;

use Docuccino\Core\Extensions\Context\MappedResponse;
use Docuccino\Core\Extensions\Context\OperationContext;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Inference\ThrownException;

/**
 * What a producer that reads the application asks before it writes a response: whether the route drops it, and
 * what a throw maps to once a dropped answer is discarded. {@see IgnoredStatuses} is the one reading of
 * `#[IgnoreResponse]` behind both, and says why it has to come first.
 */
final class IgnoredResponses
{
    /** {@see IgnoredStatuses::drops()}. */
    public static function drops(OperationContext $context, string|int $status): bool
    {
        return IgnoredStatuses::drops($context, $status);
    }

    /**
     * {@see RouteContext::mapThrow()} for a producer that must not publish a dropped status: null when
     * the route drops the status the mapped response landed on, with everything the mapping registered
     * rolled back.
     *
     * The status is read off the MAPPED draft rather than off the throw, because a mapper answers at the
     * status its own tier proves — a table entry for the exception class, a code folded out of a
     * `render()` — which is not always the one the analysis attached to the throw. Deciding beforehand on
     * the throw's status would drop a response the author never named whenever the two differ.
     *
     * Mapping is therefore a READ here, and a read leaves nothing behind: the registry rolls back to
     * where it stood, so a body converted only to be discarded hoists no component, and a diagnostic
     * raised about a body nobody will see is not reported either. A mapper's ROUTE NOTES roll back with
     * it — those are the same kind of fact reaching the document by another road, and a summary asking
     * the author to make a response foldable that they asked by name to be dropped fires exactly where
     * nothing can be done.
     *
     * What deliberately does NOT roll back is the route's DEPENDENCY FILES. A mapper read those to reach
     * its answer, so the answer — including "and it was dropped" — is a function of them, and a fragment
     * that did not re-hash them would serve a stale decision after the file that drove it changed.
     * Over-keying costs a rebuild; under-keying costs correctness.
     */
    public static function mapThrow(RouteContext $context, ThrownException $throw): ?MappedResponse
    {
        $components = $context->components()->snapshot();
        $notes = $context->notes()->snapshot();

        $mapped = $context->mapThrow($throw);

        // A throw that is no response at all ({@see AssertedThrows}) is read the same way and rolled back the
        // same way, but no declaration dropped it, so no match is recorded for one.
        if ($mapped !== null && AssertedThrows::unsent($throw, $mapped)) {
            $context->components()->restore($components);
            $context->notes()->restore($notes);

            return null;
        }

        if ($mapped === null || ! IgnoredStatuses::drops($context, $mapped->draft->status)) {
            return $mapped;
        }

        $context->components()->restore($components);
        $context->notes()->restore($notes);

        // The rollback took the match `drops()` just recorded with it. The body is rightly gone, but
        // that the declaration DROPPED something is a fact about the declaration rather than about the
        // response nobody will see, so it is recorded again on the far side — otherwise the one path
        // where an ignore does the most work is the one that reads as having done none.
        IgnoredStatuses::recordMatch($context, $mapped->draft->status);

        return null;
    }
}
