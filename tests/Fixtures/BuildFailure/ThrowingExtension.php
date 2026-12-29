<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BuildFailure;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Illuminate\Container\Container;
use RuntimeException;

/** An application's own extension that throws for two routes: by itself, and from inside the framework. */
final class ThrowingExtension implements OperationExtension
{
    public function phase(): OperationPhase
    {
        return OperationPhase::Finalize;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        match ($context->route->uri) {
            '/api/zz-thrown' => $this->signIn('hunter2'),
            '/api/zz-framework' => (new Container)->make('billing.rates'),
            default => null,
        };
    }

    private function signIn(string $password): void
    {
        throw new RuntimeException('The rates service refused '.strlen($password).' characters');
    }
}
