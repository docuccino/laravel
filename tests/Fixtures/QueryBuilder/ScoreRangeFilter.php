<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\QueryBuilder;

use Spatie\QueryBuilder\Enums\FilterOperator;
use Spatie\QueryBuilder\Filters\FiltersOperator;
use Workbench\App\Models\Gadget;

/**
 * A status such as `>active`: the operator is part of the value.
 *
 * @extends FiltersOperator<Gadget>
 */
final class ScoreRangeFilter extends FiltersOperator
{
    public function __construct()
    {
        parent::__construct(false, FilterOperator::DYNAMIC, 'and');
    }
}
