<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Support;

use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Patch\Contribution;

/**
 * The one query parameter a Laravel paginator reads to select a page: `page` for the length-aware and
 * simple paginators, `cursor` for the cursor one. Every integration documenting a Laravel-paginated
 * endpoint mints it here, so the two producers of a `page` cannot drift apart.
 *
 * A page SIZE sits beside it only where one was PROVEN. `paginate()` takes its size from the call site or
 * the model's `$perPage`, never from the request, so a size key is never assumed: an application that
 * honours one wrote that itself, and {@see RequestPageSizeReader} documents the key only when it followed
 * the paginator's size argument back to a read off the request. No read, no parameter — a guessed one
 * would name a key the endpoint ignores.
 */
final class PaginatorPageParameter
{
    /**
     * The page selector for a paginator kind, under the key {@see PaginatorPageKey} read off its call. An
     * unrecognised kind is treated as length-aware, as {@see PaginationEnvelope} treats it.
     */
    public static function for(Contribution $by, ?string $kind, ?string $name = null): ParameterFact
    {
        $name ??= self::name($kind);

        if ($kind === 'cursor') {
            return new ParameterFact('query', $name, ['type' => 'string'], required: false, by: $by, description: 'Opaque cursor for the next/previous page.');
        }

        return new ParameterFact('query', $name, ['type' => 'integer', 'minimum' => 1], required: false, by: $by, description: 'Page number.', default: 1);
    }

    /** The key a paginator reads where its call names none. */
    public static function name(?string $kind): string
    {
        return $kind === 'cursor' ? 'cursor' : 'page';
    }

    /**
     * The page-size selector for a key the trace proved the endpoint reads. Minted here so this and the
     * resource-collection producer cannot disagree about a size key any more than they can about a page one.
     *
     * The schema states the type and nothing else: an application clamps an out-of-range size to its
     * nearest bound far more often than it rejects one, and a `minimum`/`maximum` recovered from a clamp
     * would tell a consumer their value is invalid when it is merely adjusted. A `default` rides along only
     * where the read itself was written with a literal fallback, which the server uses whatever the request's
     * rules say of a size that is sent.
     */
    public static function size(Contribution $by, RequestPageSizeKey $recovered): ParameterFact
    {
        return new ParameterFact(
            'query',
            $recovered->key,
            ['type' => 'integer'],
            required: false,
            by: $by,
            description: 'Number of items per page.',
            default: $recovered->default,
            defaultUnchecked: $recovered->default !== null,
        );
    }
}
