<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Support;

use Docuccino\Laravel\Support\EitherKeyed;

/**
 * The flat page Laravel's paginators send of themselves, where nothing wraps them in a resource
 * collection: `data` beside the members a collection's envelope keeps in `meta` ({@see PaginationEnvelope})
 * and the page URLs. Every member is sent on every page, an empty one included, so all are required.
 *
 * @phpstan-import-type Part from PaginationParts
 */
final class PaginatorEnvelope
{
    /**
     * The page for `$kind`, length-aware where unknown. `$keyed` items keep the string keys they are sent under.
     *
     * @param  array<string, mixed>  $items
     * @return array<string, mixed>
     */
    public static function of(string $kind, array $items, bool $keyed, bool $sendsCurrentPageUrl): array
    {
        $built = PaginationEnvelope::builds($kind);
        $url = ['type' => 'string'];

        $properties = [
            'data' => EitherKeyed::sent($items, $keyed),
            ...PaginationEnvelope::named(PaginationEnvelope::parts($built, PageLinks::Laravel)['meta']['schema']),
            'next_page_url' => SchemaShorthand::nullableString(),
            'prev_page_url' => SchemaShorthand::nullableString(),
            ...match ($built) {
                'simple' => ['first_page_url' => $url, ...$sendsCurrentPageUrl ? ['current_page_url' => $url] : []],
                'cursor' => [],
                default => ['first_page_url' => $url, 'last_page_url' => $url],
            },
            ...array_map(PaginationParts::inline(...), self::parts($built)),
        ];

        return [
            'description' => PageComponent::description($built),
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
        ];
    }

    /**
     * The members with a component of their own. A link's `page` is optional: the "..." entry sends none.
     *
     * @return array<string, Part>
     */
    public static function parts(string $kind): array
    {
        if (PaginationEnvelope::builds($kind) !== 'length') {
            return [];
        }

        return ['links' => PaginationParts::part('PaginatorLink', 'One entry in the list of links a page is navigated by: its URL and page number, the label to show for it, and whether it is the page you are on. The URL and page number are null where there is no such page.', [
            ...SchemaShorthand::object([
                'url' => SchemaShorthand::nullableString(),
                'label' => ['type' => 'string'],
                'page' => SchemaShorthand::nullableInteger(),
                'active' => ['type' => 'boolean'],
            ]),
            'required' => ['url', 'label', 'active'],
        ], list: true)];
    }
}
