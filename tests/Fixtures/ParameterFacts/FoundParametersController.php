<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\ParameterFacts;

use Docuccino\Attributes\QueryParameter;

/** Actions whose parameters follow from what each returns, which the test says. */
final class FoundParametersController
{
    public function resource(): mixed
    {
        return null;
    }

    #[QueryParameter('include', description: 'Of the action.', required: true)]
    #[QueryParameter('fields', type: 'string')]
    public function package(): mixed
    {
        return null;
    }

    public function data(): mixed
    {
        return null;
    }

    public function paged(): mixed
    {
        return null;
    }

    public function byCursor(): mixed
    {
        return null;
    }
}
