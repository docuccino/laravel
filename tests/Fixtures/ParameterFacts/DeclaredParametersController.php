<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\ParameterFacts;

use Docuccino\Attributes\CookieParameter;
use Docuccino\Attributes\HeaderParameter;
use Docuccino\Attributes\IgnoreParam;
use Docuccino\Attributes\PathParameter;
use Docuccino\Attributes\QueryParameter;
use Workbench\App\Enums\WidgetStatus;

/** Parameters declared on the class and again on an action, which are declarations of one rank. */
#[QueryParameter('state', type: 'int', description: 'Of the class.', required: true, default: 3)]
#[QueryParameter('filter[status]', type: 'int', description: 'Of the class.', required: true)]
#[HeaderParameter('X-Tenant', type: 'string', description: 'Of the class.', required: true)]
#[CookieParameter('theme', type: '"dark"|"light"', required: false)]
final class DeclaredParametersController
{
    /** Every kind of type, and every part of a parameter. */
    #[QueryParameter('status', type: WidgetStatus::class, description: 'One of them.')]
    #[QueryParameter('statuses', type: 'list<'.WidgetStatus::class.'>', example: ['draft'])]
    #[QueryParameter('size', type: '"small"|"large"', default: 'small')]
    #[QueryParameter('limit', type: 'int|null', required: false, default: 25, example: 50)]
    #[QueryParameter('ratio', type: 'float', default: 1.0)]
    #[QueryParameter('range', type: 'int<1, 10>')]
    #[QueryParameter('labels', type: 'array<string, string>', example: ['a' => 'b'])]
    #[QueryParameter('point', type: 'array{x: int, y?: int}')]
    #[QueryParameter('anything', type: 'mixed', description: 'Not said.')]
    #[QueryParameter('since', type: 'string', format: 'date')]
    #[QueryParameter('until', format: 'date')]
    #[QueryParameter('named')]
    #[HeaderParameter('X-Attempt', type: 'int', example: 2)]
    #[PathParameter('item', type: 'int', description: 'Its number.', example: 7)]
    public function every(string $item): array
    {
        return [];
    }

    /** The class says each of these too. */
    #[QueryParameter('state', type: 'string', description: 'Of the action.', format: 'uuid', required: false)]
    #[QueryParameter('filter[status]', type: 'string', description: 'Of the action.', required: false, example: 'draft')]
    #[HeaderParameter('X-Tenant', type: 'int', description: 'Of the action.', required: false)]
    #[CookieParameter('theme', type: 'string', description: 'Of the action.')]
    public function both(): array
    {
        return [];
    }

    /** Declared by the class, and not for this one. */
    #[IgnoreParam('state')]
    #[IgnoreParam('X-Tenant', in: 'header')]
    #[IgnoreParam('filter[status]')]
    public function neither(): array
    {
        return [];
    }
}
