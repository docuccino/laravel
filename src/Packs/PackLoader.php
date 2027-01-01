<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Packs;

use Closure;
use Docuccino\Core\Packs\PackMiddleware;
use Docuccino\Core\Packs\PackReader;
use Docuccino\Core\Packs\PackResolver;
use Docuccino\Core\Packs\PackRules;
use Docuccino\Core\Packs\ResolvedPacks;
use Docuccino\Laravel\Support\RouteAuthentication;

/**
 * Turns the packs a build finds into the extensions that speak for them.
 *
 * @internal
 *
 * @phpstan-import-type MiddlewareEntry from PackMiddleware
 */
final readonly class PackLoader
{
    /** Who states what any of the build's own packs requires; a provenance record names one producer. */
    private const string MIDDLEWARE = 'packs';

    /**
     * @param  Closure(string): ?string  $installedVersion
     * @param  Closure(): RouteAuthentication  $authentication  asked for each build, since a request may end before this does
     */
    public function __construct(
        private PackFiles $files,
        private Closure $installedVersion,
        private Closure $authentication,
    ) {}

    public function load(mixed $listed): LoadedPacks
    {
        [$files, $diagnostics] = $this->files->find($listed);
        $authentication = ($this->authentication)();
        $authentication->packed = [];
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

        $resolved = (new PackResolver(new LaravelPackHost($this->installedVersion, $this->files->isPackageFile(...))))->resolve($packs);

        /** @var array<string, MiddlewareEntry> $middleware */
        $middleware = array_map(static fn (array $claim): array => [...$claim['entry'], 'pack' => self::MIDDLEWARE, 'from' => $claim['pack']], $resolved->middleware);
        $authentication->packed = $middleware;

        return new LoadedPacks(
            $this->extensions($resolved, $authentication),
            $resolved->statuses,
            [...$diagnostics, ...$resolved->diagnostics],
        );
    }

    /** @return list<object> */
    private function extensions(ResolvedPacks $resolved, RouteAuthentication $authentication): array
    {
        $extensions = $resolved->constraints === [] ? [] : [new PackRules($resolved->constraints, $resolved->fingerprints)];
        foreach (array_unique(array_column($resolved->errors, 'pack')) as $pack) {
            $extensions[] = new PackErrors($pack, $resolved->errors, $resolved->fingerprints);
        }

        if ($resolved->middleware !== []) {
            $extensions[] = new PackAuthorization($authentication, self::MIDDLEWARE, $resolved->fingerprints, true);
        }

        return $extensions;
    }
}
