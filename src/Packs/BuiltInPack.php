<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Packs;

use Docuccino\Core\Packs\PackFile;
use Docuccino\Core\Packs\PackOrigin;
use Docuccino\Core\Packs\PackReader;
use Docuccino\Laravel\Support\RouteAuthentication;
use LogicException;

/**
 * A pack Docuccino ships for a package it knows, from `resources/packs`, read once. Whether it applies is
 * its integration's to say, so none states a `when`.
 *
 * @internal
 *
 * @phpstan-import-type Authenticators from RouteAuthentication
 */
abstract class BuiltInPack extends PackAuthorization
{
    protected const string PACK = '';

    /** @var array<string, Authenticators> */
    private static array $read = [];

    final public function __construct(RouteAuthentication $authentication)
    {
        parent::__construct($authentication, static::PACK);
    }

    /** @return Authenticators */
    public static function authenticators(): array
    {
        if (isset(self::$read[static::PACK])) {
            return self::$read[static::PACK];
        }

        $file = static::PACK.'.yaml';
        [$pack, $problems] = (new PackReader)->read(new PackFile(dirname(__DIR__, 2).'/resources/packs/'.$file, $file, PackOrigin::Adapter));
        /** @var Authenticators $entries */
        $entries = $pack->middleware ?? throw new LogicException($problems[0]->message ?? 'A built-in pack cannot be read.');
        foreach ($entries as $class => $entry) {
            // The package's own errors are not published as a pack's; only the status of one is needed here.
            $status = $pack->errors[$entry['denied'] ?? '']['status'] ?? null;
            $entries[$class] = [...$entry, 'pack' => $pack->name, 'deniedStatus' => is_int($status) ? $status : null];
        }

        return self::$read[static::PACK] = $entries;
    }
}
