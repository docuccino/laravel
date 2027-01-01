<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Pipeline;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Core\Support\Fqcn;

/**
 * Reports the controllers that share a default tag.
 *
 * @internal
 */
final class TagCollisions
{
    /**
     * One info per tag that two different controllers landed under by default because they share a
     * short name. Merging tags is not itself wrong — a tag is a display grouping, nothing is renamed and
     * no shape is lost, and an author may well have meant `Api\UserController` and
     * `Admin\UserController` to read as one `User` group — so this reports the merge and names the way
     * out rather than splitting a grouping nobody asked to split.
     *
     * Two DIFFERENT short names meeting on one tag got there through the tag mapper, which is the
     * author's own configuration answering the question, so that merge is not reported.
     *
     * @param  list<OperationFragment>  $fragments
     * @return list<Diagnostic>
     */
    public static function of(array $fragments, DocumentConfig $document): array
    {
        /** @var array<string, array<string, array<string, true>>> $claimants tag → short name → class */
        $claimants = [];

        foreach ($fragments as $fragment) {
            $class = $fragment->actionClass;
            $tag = $class === null ? null : $document->defaultTag($class);

            // Only the tag the default strategy derived: an explicit #[Group] on both controllers is
            // the author saying they belong together, and reporting that would be noise.
            if ($class !== null && $tag !== null && in_array($tag, $fragment->operation->tags, true)) {
                $claimants[$tag][Fqcn::short($class)][$class] = true;
            }
        }

        ksort($claimants);
        $diagnostics = [];

        foreach ($claimants as $tag => $byShortName) {
            $names = [];
            foreach ($byShortName as $classes) {
                if (count($classes) > 1) {
                    array_push($names, ...array_map(strval(...), array_keys($classes)));
                }
            }

            if ($names === []) {
                continue;
            }

            sort($names);

            // The mapper sees only the short name, so `tags.map` cannot tell these apart: #[Group] can.
            $diagnostics[] = new Diagnostic(
                severity: Severity::Info,
                code: 'tags.name-collision',
                message: sprintf('Tag "%s" is the default tag of distinct controllers (%s), so their operations are grouped together.', $tag, implode(', ', $names)),
                help: 'Intended? Nothing to do. Otherwise give one of them a tag of its own with #[Group].',
            );
        }

        return $diagnostics;
    }
}
