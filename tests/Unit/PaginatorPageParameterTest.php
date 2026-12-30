<?php

declare(strict_types=1);

use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Integrations\Support\PaginatorPageParameter;
use Docuccino\Laravel\Integrations\Support\RequestPageSizeKey;

/**
 * The one place a Laravel page selector is minted, pinned per kind — including the kind it has never
 * heard of, which degrades to the length-aware key exactly as the envelope builder does.
 */
it('mints the key each paginator kind reads', function (?string $kind, string $name, array $schema, ?int $default, string $description): void {
    $spec = PaginatorPageParameter::for(Contribution::integration('pages'), $kind);

    expect($spec->name)->toBe($name)
        ->and($spec->schema)->toBe($schema)
        ->and($spec->description)->toBe($description)
        ->and($spec->default)->toBe($default)
        ->and($spec->required)->toBeFalse();
})->with([
    'length' => ['length', 'page', ['type' => 'integer', 'minimum' => 1], 1, 'Page number.'],
    'simple' => ['simple', 'page', ['type' => 'integer', 'minimum' => 1], 1, 'Page number.'],
    'cursor' => ['cursor', 'cursor', ['type' => 'string'], null, 'Opaque cursor for the next/previous page.'],
    'an unknown kind' => ['weekly', 'page', ['type' => 'integer', 'minimum' => 1], 1, 'Page number.'],
    'no kind at all' => [null, 'page', ['type' => 'integer', 'minimum' => 1], 1, 'Page number.'],
]);

it('carries the name the call site chose instead of the default', function (?string $kind, string $name): void {
    expect(PaginatorPageParameter::for(Contribution::integration('pages'), $kind, $name)->name)->toBe($name);
})->with([
    'a renamed page' => ['length', 'p'],
    'a renamed cursor' => ['cursor', 'after'],
]);

it('mints a page-size selector stating the type and, only where proven, the default', function (?int $default): void {
    // No `minimum`/`maximum`: an app clamps an out-of-range size far more often than it rejects one, and a
    // bound recovered from a clamp would call a value invalid that is merely adjusted.
    $spec = PaginatorPageParameter::size(Contribution::integration('pages'), new RequestPageSizeKey('per_page', $default));

    expect($spec->name)->toBe('per_page')
        ->and($spec->schema)->toBe(['type' => 'integer'])
        ->and($spec->default)->toBe($default)
        ->and($spec->description)->toBe('Number of items per page.')
        // A page size is never required — omitting it is what asks for the endpoint's own default.
        ->and($spec->required)->toBeFalse()
        // The server uses it whatever the request's rules say, so somebody has to hold it to them.
        ->and($spec->defaultUnchecked)->toBe($default !== null);
})->with([
    'a proven default' => [15],
    'no honest default' => [null],
]);

it('mints the size selector under whatever key the app reads, not a spelling of its own', function (): void {
    expect(PaginatorPageParameter::size(Contribution::integration('pages'), new RequestPageSizeKey('limit'))->name)->toBe('limit');
});
