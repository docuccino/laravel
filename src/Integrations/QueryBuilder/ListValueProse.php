<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\QueryBuilder;

/** What the application already says about a value of a sort, include or fields list. */
interface ListValueProse
{
    /** What an include name loads, or null where nothing says. */
    public function include(string $name): ?string;

    /** What a sort or fields column holds, or null where nothing says. */
    public function column(string $column): ?string;
}
