<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Support;

/**
 * The schemas for what `json_encode` makes of a PHP array, which its keys decide: a list where they run 0…n-1,
 * an object where they do not, and `[]`, never `{}`, where there are none. Where only the request can say, the
 * schema admits both.
 */
final class EitherKeyed
{
    /**
     * @param  array<array-key, mixed>  $items
     * @return array<string, mixed>
     */
    public static function schema(array $items): array
    {
        return ['type' => ['array', 'object'], 'items' => $items, 'additionalProperties' => $items];
    }

    /**
     * A collection's items as they are sent: a list, or where keys are preserved the array or object
     * the keys make it.
     *
     * @param  array<array-key, mixed>  $items
     * @return array<string, mixed>
     */
    public static function sent(array $items, bool $preserved): array
    {
        return $preserved
            ? self::schema($items)
            : ['type' => 'array', 'items' => $items];
    }

    /**
     * An object schema that may also be sent as the empty array `[]`.
     *
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    public static function orEmpty(array $object): array
    {
        return ['anyOf' => [$object, ['type' => 'array', 'maxItems' => 0]]];
    }
}
