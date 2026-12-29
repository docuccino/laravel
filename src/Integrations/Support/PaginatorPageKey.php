<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Support;

/**
 * Reads which query key a paginating call takes its page from: the name the call site gave it, else the
 * default of the selector {@see PaginatorPageParameter} publishes for that kind.
 */
final class PaginatorPageKey
{
    /**
     * Where each of Laravel's own terminals takes the key's name —
     * `paginate($perPage, $columns, $pageName)`, `cursorPaginate($perPage, $columns, $cursorName)`.
     *
     * @var array<string, string>
     */
    private const NAME_ARGUMENT = [
        'paginate' => 'pageName',
        'simplePaginate' => 'pageName',
        'cursorPaginate' => 'cursorName',
    ];

    /** The name argument's position in all three signatures. */
    private const NAME_POSITION = 2;

    /**
     * The key for the terminal a trace actually reached, read off that call's folded arguments
     * ({@see FoldedArguments}). Null when the call site renamed the key to something unfoldable, and null
     * again when the call carries a spread and the name argument may be in there: a guessed `page` names a
     * key the endpoint does not read. Only Laravel's own terminals take the argument; a custom one
     * forwards to `paginate($perPage)` and keeps the default.
     *
     * @param  array<array-key, string|int|float|bool|null>|null  $args
     */
    public static function of(?string $terminal, ?string $kind, ?array $args): ?string
    {
        $default = PaginatorPageParameter::for($kind)->name;

        $argument = self::NAME_ARGUMENT[$terminal ?? ''] ?? null;
        if ($argument === null) {
            return $default;
        }

        if ($args === null) {
            return null;
        }

        if (! array_key_exists($argument, $args) && ! array_key_exists(self::NAME_POSITION, $args)) {
            return $default;
        }

        return self::nameArg($args, $argument) ?? self::nameArg($args, self::NAME_POSITION);
    }

    /** @param  array<array-key, string|int|float|bool|null>  $args */
    private static function nameArg(array $args, string|int $key): ?string
    {
        $value = $args[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
