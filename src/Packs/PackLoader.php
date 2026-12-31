<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Packs;

use Closure;
use Docuccino\Core\Packs\PackReader;
use Docuccino\Core\Packs\PackResolver;
use Docuccino\Core\Packs\PackRules;
use Docuccino\Core\Packs\ResolvedPacks;

/**
 * Turns the packs a build finds into the extensions that speak for them.
 *
 * @internal
 */
final readonly class PackLoader
{
    /** @param  Closure(string): ?string  $installedVersion */
    public function __construct(
        private PackFiles $files,
        private Closure $installedVersion,
    ) {}

    public function load(mixed $listed): LoadedPacks
    {
        [$files, $diagnostics] = $this->files->find($listed);
        if ($files === []) {
            return new LoadedPacks(diagnostics: $diagnostics);
        }

        $packs = [];
        $reader = new PackReader;
        foreach ($files as $file) {
            [$pack, $problems] = $reader->read($file);
            $diagnostics = [...$diagnostics, ...$problems];
            if ($pack !== null) {
                $packs[] = $pack;
            }
        }

        $resolved = (new PackResolver(new LaravelPackHost($this->installedVersion)))->resolve($packs);

        return new LoadedPacks(
            self::extensions($resolved),
            $resolved->statuses,
            [...$diagnostics, ...$resolved->diagnostics],
        );
    }

    /** @return list<object> */
    private static function extensions(ResolvedPacks $resolved): array
    {
        $extensions = $resolved->constraints === [] ? [] : [new PackRules($resolved->constraints, $resolved->fingerprints)];
        foreach (array_unique(array_column($resolved->errors, 'pack')) as $pack) {
            $extensions[] = new PackErrors($pack, $resolved->errors, $resolved->fingerprints);
        }

        return $extensions;
    }
}
