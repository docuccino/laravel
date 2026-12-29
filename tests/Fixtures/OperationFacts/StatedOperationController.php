<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\OperationFacts;

use Docuccino\Attributes\BodyParameter;
use Docuccino\Attributes\DeprecatedOperation;
use Docuccino\Attributes\Description;
use Docuccino\Attributes\Group;
use Docuccino\Attributes\Internal;
use Docuccino\Attributes\OperationId;
use Docuccino\Attributes\Summary;
use Illuminate\Http\JsonResponse;

/** One action for each way an operation is described, and for each of those that overrules another. */
final class StatedOperationController
{
    /**
     * Written for whoever maintains it.
     *
     * Also written for whoever maintains it.
     *
     * @deprecated Said in the docblock.
     */
    #[OperationId('listStated')]
    #[Group('First')]
    #[Group('Second')]
    #[Summary('Lists them.')]
    #[Description(text: "Every one of them.\n\n- newest first")]
    #[DeprecatedOperation(reason: 'Said in the attribute.')]
    #[Internal]
    public function everything(): JsonResponse
    {
        return new JsonResponse([]);
    }

    /**
     * Only a docblock.
     *
     * With a description.
     *
     * @deprecated Use the other.
     */
    public function docblock(): JsonResponse
    {
        return new JsonResponse([]);
    }

    /**
     * A docblock and a reason.
     *
     * The reason goes beneath this.
     */
    #[DeprecatedOperation(reason: 'It is slow.')]
    public function reason(): JsonResponse
    {
        return new JsonResponse([]);
    }

    /** Fills in a body. */
    #[Description(text: 'Send the whole of it.', request: true)]
    #[BodyParameter('title', type: 'string')]
    public function filled(): JsonResponse
    {
        return new JsonResponse([]);
    }

    public function nothing(): JsonResponse
    {
        return new JsonResponse([]);
    }
}
