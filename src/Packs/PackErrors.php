<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Packs;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\ExceptionToResponse;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Packs\ResolvedPacks;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Integrations\Support\AppRenderedErrors;
use Docuccino\Laravel\Integrations\Support\FrameworkExceptionTable;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The errors one pack describes. After the application's own handler and any mapper written for the
 * exception, ahead of the framework's defaults. Each instance knows every pack's entries, so the nearest
 * class answers whichever pack it is in.
 *
 * @internal
 *
 * @phpstan-import-type ResolvedEntry from ResolvedPacks
 */
#[ExtensionOrder(priority: Priorities::LATE + 50)]
final readonly class PackErrors implements ExceptionToResponse
{
    /**
     * @param  array<string, ResolvedEntry>  $entries  by exception class, every pack's
     * @param  list<string>  $fingerprints  {@see ResolvedPacks::$fingerprints}
     */
    public function __construct(
        private string $pack,
        private array $entries,
        public array $fingerprints = [],
    ) {}

    public function producer(): string
    {
        return 'integration:'.$this->pack;
    }

    public function supports(ThrownException $exception, RouteContext $context): bool
    {
        return $this->entry($exception->exceptionFqcn) !== null;
    }

    public function toResponse(ThrownException $exception, RouteContext $context, ComponentRegistry $components): ?ResponseDraft
    {
        $claim = $this->entry($exception->exceptionFqcn);
        if ($claim === null) {
            return null;
        }

        /** @var array{status: int, component?: string, description?: string, mediaType?: string, schema?: array<string, mixed>} $entry */
        $entry = $claim['entry'];
        $status = (string) $entry['status'];

        $read = self::statusOf($exception);
        if ($read !== null && $read !== $entry['status']) {
            $components->addDiagnostic(new Diagnostic(
                severity: Severity::Warning,
                code: 'pack.status-differs',
                message: sprintf('Pack %s says %s answers with %s, and the code answers with %d here, so the pack is not used for it.', $claim['label'], $exception->exceptionFqcn, $status, $read),
                source: $context->actionSource(),
                routeSignature: $context->route->signature(),
                help: 'Correct the status in the pack, or remove the entry where the exception has no status of its own.',
            ));

            return null;
        }

        $by = Contribution::integration($this->pack);
        $draft = new ResponseDraft($status);
        $draft->setDescription($entry['description'] ?? FrameworkExceptionTable::reason($status), $by);

        // A package knows the body it sends, not the one an application's own renderer sends instead.
        if (! isset($entry['schema']) || (! $claim['project'] && AppRenderedErrors::includes($context, $exception->exceptionFqcn))) {
            return $draft;
        }

        isset($entry['component'])
            ? $draft->claimComponentName($entry['component'], $by)
            : $draft->claimComponentName(FrameworkExceptionTable::componentName($status), $by, isStatusDefault: true);

        $content = $draft->content($entry['mediaType'] ?? 'application/json');
        foreach ($entry['schema'] as $keyword => $value) {
            $content->set((string) $keyword, $value, $by);
        }

        return $draft;
    }

    /**
     * The status the code gives the exception. A 500 on one that is no HTTP exception is not such a status, only
     * what Laravel answers when nothing renders it, and saying what does is what the pack is for.
     */
    private static function statusOf(ThrownException $exception): ?int
    {
        $isUnhandled = $exception->httpStatusHint === 500 && ! is_a($exception->exceptionFqcn, HttpExceptionInterface::class, true);

        return $isUnhandled ? null : $exception->httpStatusHint;
    }

    /**
     * The entry for the class or its nearest parent, where it is this pack's.
     *
     * @return ResolvedEntry|null
     */
    private function entry(string $class): ?array
    {
        $parents = class_exists($class) ? array_values(class_parents($class)) : [];
        foreach ([ltrim($class, '\\'), ...$parents] as $candidate) {
            if (isset($this->entries[$candidate])) {
                return $this->entries[$candidate]['pack'] === $this->pack ? $this->entries[$candidate] : null;
            }
        }

        return null;
    }
}
