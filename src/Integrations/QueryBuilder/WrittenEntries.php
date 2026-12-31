<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\QueryBuilder;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * The entries an allow-list may hold, read off how it is written: through `array_filter()` and its like, spreads
 * and both sides of a condition. An entry only some requests are allowed is listed with the rest, since a list
 * without it would call their request invalid.
 *
 * @internal
 */
final class WrittenEntries
{
    /** Functions which answer with nothing but members of the lists they are given, by how many lists they take. */
    private const LIST_FUNCTIONS = ['array_filter' => 1, 'array_values' => 1, 'array_merge' => PHP_INT_MAX];

    /**
     * What one argument contributes. An expression this does not read into is handed back as written, for the
     * caller to fold or to report.
     *
     * @return list<array{0: Expr, 1: ?Node}> each entry with the list item it is written as, if any
     */
    public static function of(Node\Arg $argument): array
    {
        // Without the spread an argument is a list or a single entry, and only the literal says which.
        return self::ofList($argument->value) ?? self::ofEntry($argument->value, null);
    }

    /** @return list<array{0: Expr, 1: ?Node}>|null null where the expression does not show it is a list */
    private static function ofList(Expr $list): ?array
    {
        if ($list instanceof Expr\Array_) {
            $entries = [];
            foreach ($list->items as $item) {
                array_push($entries, ...($item->unpack ? self::ofList($item->value) : null) ?? self::ofEntry($item->value, $item));
            }

            return $entries;
        }

        $lists = match (true) {
            $list instanceof Expr\Ternary => [$list->if ?? $list->cond, $list->else],
            $list instanceof Expr\FuncCall => self::arguments($list),
            default => [],
        };

        $entries = [];
        $isList = false;
        foreach ($lists as $part) {
            $read = self::ofList($part);
            $isList = $isList || $read !== null;
            array_push($entries, ...$read ?? self::ofEntry($part, null));
        }

        return $isList ? $entries : null;
    }

    /** @return list<Expr> the lists the call passes on, none where it is no such function */
    private static function arguments(Expr\FuncCall $call): array
    {
        $taken = $call->name instanceof Node\Name ? self::LIST_FUNCTIONS[$call->name->toLowerString()] ?? 0 : 0;
        if ($taken === 0 || $call->isFirstClassCallable()) {
            return [];
        }

        $lists = [];
        foreach (array_slice($call->getArgs(), 0, $taken) as $argument) {
            if ($argument->unpack || $argument->name !== null) {
                return [];
            }
            $lists[] = $argument->value;
        }

        return $lists;
    }

    /** @return list<array{0: Expr, 1: ?Node}> */
    private static function ofEntry(Expr $entry, ?Node $item): array
    {
        if ($entry instanceof Expr\Ternary) {
            return [...self::ofEntry($entry->if ?? $entry->cond, $item), ...self::ofEntry($entry->else, $item)];
        }

        // What `array_filter()` is there to drop.
        $absent = $entry instanceof Expr\ConstFetch && in_array($entry->name->toLowerString(), ['null', 'false'], true);

        return $absent ? [] : [[$entry, $item]];
    }
}
