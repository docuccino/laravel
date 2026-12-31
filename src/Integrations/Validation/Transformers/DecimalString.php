<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Validation\Transformers;

use Docuccino\Core\Extensions\Validation\ValidationField;

/**
 * A number written as a string, which is the only form that keeps the places a `decimal` rule counts. Its format
 * tells the rules that bound its value that no length is meant.
 */
final class DecimalString
{
    public const FORMAT = 'decimal';

    public static function is(ValidationField $field): bool
    {
        return $field->get('format') === self::FORMAT && in_array('string', $field->types(), true);
    }

    /** What `validateDecimal()` takes of the strings that are numbers. */
    public static function pattern(int $least, int $most): string
    {
        $places = $least === $most ? '{'.$least.'}' : '{'.$least.','.$most.'}';

        return match (true) {
            $most === 0 => '^[+-]?[0-9]+\\.?$',
            $least === 0 => '^[+-]?(?:[0-9]+(?:\\.[0-9]'.$places.')?|\\.[0-9]{1,'.$most.'})$',
            default => '^[+-]?[0-9]*\\.[0-9]'.$places.'$',
        };
    }

    /** One, with as many places. */
    public static function one(int $places): string
    {
        return $places === 0 ? '1' : '1.'.str_repeat('0', $places);
    }

    /** State a bound on the value, and withdraw {@see one()} as the example where it is outside. */
    public static function bound(ValidationField $field, string $note, bool $holdsOne): void
    {
        $field->note($note);
        if (! $holdsOne) {
            $field->proposeExample(null);
        }
    }
}
