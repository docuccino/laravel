<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Inference\ConstValue;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\FoldsCallReturns;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeScope;
use Error;
use PhpParser\Node;

/** A {@see StubTraceScope} that cannot read the string `boom`, type `$boom` or follow a call to `boom()`. */
final class ThrowingTraceScope implements FoldsCallReturns, TypeScope
{
    public function __construct(private readonly StubTraceScope $scope) {}

    public function constantValueOf(Node\Expr $expr): ?ConstValue
    {
        return $expr instanceof Node\Scalar\String_ && $expr->value === 'boom' ? throw new Error('Interface "Vendor\Absent" not found') : $this->scope->constantValueOf($expr);
    }

    public function deferReturnFold(Node\Expr $call, callable $onFolded): bool
    {
        return $call instanceof Node\Expr\MethodCall && $call->name instanceof Node\Identifier && $call->name->toString() === 'boom'
            ? throw new Error('Interface "Vendor\Absent" not found')
            : $this->scope->deferReturnFold($call, $onFolded);
    }

    public function typeOf(Node\Expr $expr): DType
    {
        return $expr instanceof Node\Expr\Variable && $expr->name === 'boom' ? throw new Error('Interface "Vendor\Absent" not found') : $this->scope->typeOf($expr);
    }

    public function location(Node $node): SourceLocation
    {
        return $this->scope->location($node);
    }
}
