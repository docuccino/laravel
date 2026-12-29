<?php

declare(strict_types=1);

use Docuccino\Laravel\Integrations\Support\PaginatorPageParameter;
use Docuccino\Laravel\Integrations\Support\RequestPageSizeKey;

/**
 * The one place a Laravel page selector is minted, pinned per kind — including the kind it has never
 * heard of, which degrades to the length-aware key exactly as the envelope builder does.
 */
it('mints the key each paginator kind reads', function (?string $kind, string $name, array $schema, string $description): void {
    $spec = PaginatorPageParameter::for($kind);

    expect($spec->name)->toBe($name)
        ->and($spec->schema)->toBe($schema)
        ->and($spec->description)->toBe($description)
        ->and($spec->style)->toBeNull()
        ->and($spec->explode)->toBeNull()
        ->and($spec->example)->toBeNull();
})->with([
    'length' => ['length', 'page', ['type' => 'integer', 'default' => 1, 'minimum' => 1], 'Page number.'],
    'simple' => ['simple', 'page', ['type' => 'integer', 'default' => 1, 'minimum' => 1], 'Page number.'],
    'cursor' => ['cursor', 'cursor', ['type' => 'string'], 'Opaque cursor for the next/previous page.'],
    'an unknown kind' => ['weekly', 'page', ['type' => 'integer', 'default' => 1, 'minimum' => 1], 'Page number.'],
    'no kind at all' => [null, 'page', ['type' => 'integer', 'default' => 1, 'minimum' => 1], 'Page number.'],
]);

it('carries the name the call site chose instead of the default', function (?string $kind, string $name): void {
    expect(PaginatorPageParameter::for($kind, $name)->name)->toBe($name);
})->with([
    'a renamed page' => ['length', 'p'],
    'a renamed cursor' => ['cursor', 'after'],
]);

it('mints a page-size selector stating the type and, only where proven, the default', function (?int $default, array $schema): void {
    // No `minimum`/`maximum`: an app clamps an out-of-range size far more often than it rejects one, and a
    // bound recovered from a clamp would call a value invalid that is merely adjusted.
    $spec = PaginatorPageParameter::size(new RequestPageSizeKey('per_page', $default));

    expect($spec->name)->toBe('per_page')
        ->and($spec->schema)->toBe($schema)
        ->and($spec->description)->toBe('Number of items per page.')
        // A page size is never required — omitting it is what asks for the endpoint's own default.
        ->and($spec->style)->toBeNull();
})->with([
    'a proven default' => [15, ['type' => 'integer', 'default' => 15]],
    'no honest default' => [null, ['type' => 'integer']],
]);

it('mints the size selector under whatever key the app reads, not a spelling of its own', function (): void {
    expect(PaginatorPageParameter::size(new RequestPageSizeKey('limit'))->name)->toBe('limit');
});
