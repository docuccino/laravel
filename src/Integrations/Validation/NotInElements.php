<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Validation;

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;

/**
 * Whether the installed Laravel's `not_in` refuses an array holding ANY listed element. Before 12.75 and
 * 13.45 it refused only one whose every element is listed, `[]` included. The framework is asked rather than
 * its version read, so a release that moves the answer again is followed; `composer.lock` keys the cache.
 */
final class NotInElements
{
    private static ?bool $refusesAny = null;

    public static function refusesAny(): bool
    {
        return self::$refusesAny ??= (new Factory(new Translator(new ArrayLoader, 'en')))
            ->make(['k' => ['listed', 'other']], ['k' => 'array|not_in:listed'])
            ->fails();
    }
}
