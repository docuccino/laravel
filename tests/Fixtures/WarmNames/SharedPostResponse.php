<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\WarmNames;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Patch\Contribution;

/** Answers every operation with a shared response of one name, holding the `Post` its route is about. */
final class SharedPostResponse implements OperationExtension
{
    public function phase(): OperationPhase
    {
        return OperationPhase::Errors;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $post = $context->actionRef->class === OtherPostController::class ? Other\Post::class : Post::class;
        $schema = $context->components->reference('Post', ['type' => 'string', 'enum' => array_column($post::cases(), 'value')], $post);
        $shared = $context->components->referenceResponse('Shared', [
            'description' => 'Shared',
            'content' => ['application/json' => ['schema' => $schema]],
        ]);

        $operation->response('418')->setRef($shared['$ref'], Contribution::integration('acme'));
    }
}
