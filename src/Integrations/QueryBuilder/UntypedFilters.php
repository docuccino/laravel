<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\QueryBuilder;

use Docuccino\Core\Extensions\Context\OperationContext;
use Docuccino\Core\Extensions\Context\RouteNotes;

/**
 * The filters this route recovered that the integration could not type
 * ({@see QueryBuilderParameters::typesNothing()}), each against the parameter it was STATED a member of, so
 * {@see QueryBuilderUntypedFilterExtension}'s end-of-build report never re-derives one from config. A
 * {@see OperationContext::notes()} channel because the two are separate passes, and it rides the operation
 * fragment so a warm hit still reports.
 */
final class UntypedFilters
{
    private const string CHANNEL = 'query-builder.untyped-filter';

    /**
     * @param  string  $of  the query parameter $filter is one key of
     */
    public static function record(OperationContext $context, string $of, string $filter): void
    {
        $context->notes()->record(self::CHANNEL, $of, $filter);
    }

    /**
     * Query parameter ⇒ the filters that are a key of it, sorted by {@see RouteNotes::all()} so the report
     * never depends on the order the chain declared them.
     *
     * @return array<array-key, list<string>>
     */
    public static function recorded(OperationContext $context): array
    {
        return $context->notes()->all()[self::CHANNEL] ?? [];
    }
}
