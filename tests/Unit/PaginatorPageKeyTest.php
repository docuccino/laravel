<?php

declare(strict_types=1);

use Docuccino\Laravel\Integrations\Support\PaginatorPageKey;

it('reads the name argument of every terminal that takes one, positionally or by name', function (string $terminal, string $kind, ?array $args, ?string $name): void {
    expect(PaginatorPageKey::of($terminal, $kind, $args))->toBe($name);
})->with([
    // paginate($perPage, $columns, $pageName) / cursorPaginate($perPage, $columns, $cursorName).
    'paginate, unnamed' => ['paginate', 'length', [0 => 20], 'page'],
    'paginate, positional' => ['paginate', 'length', [0 => 20, 1 => null, 2 => 'p'], 'p'],
    'paginate, by name' => ['paginate', 'length', ['perPage' => 20, 'pageName' => 'p'], 'p'],
    'simplePaginate, unnamed' => ['simplePaginate', 'simple', [], 'page'],
    'simplePaginate, positional' => ['simplePaginate', 'simple', [0 => 20, 1 => null, 2 => 'p'], 'p'],
    'simplePaginate, by name' => ['simplePaginate', 'simple', ['pageName' => 'p'], 'p'],
    'cursorPaginate, unnamed' => ['cursorPaginate', 'cursor', [0 => 20], 'cursor'],
    'cursorPaginate, positional' => ['cursorPaginate', 'cursor', [0 => 20, 1 => null, 2 => 'after'], 'after'],
    'cursorPaginate, by name' => ['cursorPaginate', 'cursor', ['cursorName' => 'after'], 'after'],
    // A terminal outside the table takes no name argument of its own — it forwards to `paginate($perPage)`,
    // so the default key stands however many arguments its own signature has.
    'a custom terminal' => ['paginateList', 'length', [0 => 25, 1 => 'anything', 2 => 'else'], 'page'],
    // Written but unfoldable: a guessed `page` would name a key the endpoint does not read.
    'an unfoldable positional name' => ['paginate', 'length', [0 => 20, 1 => null, 2 => null], null],
    'an unfoldable named name' => ['cursorPaginate', 'cursor', ['cursorName' => null], null],
    'a name that folded to the empty string' => ['paginate', 'length', [2 => ''], null],
    // A spread makes every position unknown rather than absent, and the terminal that takes a name
    // argument may have been handed one in there — so no key, for the same reason as an unfoldable one.
    'a spread that may hold the name' => ['paginate', 'length', null, null],
    'a spread on a cursor terminal' => ['cursorPaginate', 'cursor', null, null],
    // A custom terminal takes no name argument whatever its own signature holds, so the default stands.
    'a spread on a custom terminal' => ['paginateList', 'length', null, 'page'],
]);

it('keeps the default key when no terminal was recorded at all', function (): void {
    expect(PaginatorPageKey::of(null, 'length', []))->toBe('page');
});
