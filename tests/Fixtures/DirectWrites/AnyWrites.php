<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DirectWrites;

use Closure;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;

/** Writes on each operation, last of all, whatever the test says. */
final class AnyWrites implements OperationExtension
{
    /** @var (Closure(OperationDraft, RouteContext): mixed)|null */
    public static ?Closure $write = null;

    public function phase(): OperationPhase
    {
        return OperationPhase::Finalize;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        (self::$write ?? static fn (): null => null)($operation, $context);
    }
}
