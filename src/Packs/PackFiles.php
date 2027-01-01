<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Packs;

use Docuccino\Core\Config\ConfigFile;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Packs\PackFile;
use Docuccino\Core\Packs\PackOrigin;
use Docuccino\Core\Support\ConfinedPath;
use Docuccino\Laravel\Routing\VendorRoutePolicy;

/**
 * Finds the pack files a build reads: the ones `packs` lists in docuccino.yaml, and the ones installed
 * packages name under `extra.docuccino.packs`. A path is read only inside the project, or inside the
 * package that names it, links included.
 *
 * @internal
 */
final readonly class PackFiles
{
    /** @param  string|null  $vendorDir  composer's vendor directory, null where there is none */
    public function __construct(
        private string $basePath,
        private ?string $vendorDir,
    ) {}

    /**
     * @param  mixed  $listed  the `packs` setting
     * @return array{0: list<PackFile>, 1: list<Diagnostic>}
     */
    public function find(mixed $listed): array
    {
        $files = [];
        $diagnostics = [];

        foreach (array_unique((array) $listed, SORT_REGULAR) as $path) {
            $file = $this->file($path, $this->basePath, '', PackOrigin::Project);
            $file instanceof PackFile ? $files[] = $file : $diagnostics[] = $file;
        }

        foreach ($this->packages() as $name => [$root, $paths]) {
            foreach ((array) $paths as $path) {
                $file = $this->file($path, $root, $name, PackOrigin::Package);
                $file instanceof PackFile ? $files[] = $file : $diagnostics[] = $file;
            }
        }

        return [$files, $diagnostics];
    }

    /**
     * Where each listed pack is or would be, for a watch session.
     *
     * @return list<string>
     */
    public function listedPaths(mixed $listed): array
    {
        $paths = [];
        foreach ((array) $listed as $path) {
            $resolved = is_string($path) && $path !== '' ? ConfinedPath::resolve($this->basePath, $path) : null;
            if ($resolved !== null) {
                $paths[] = $resolved;
            }
        }

        return $paths;
    }

    /**
     * Whether this pack may take a file for a package's. What is in the application's folder and not in vendor/ is
     * the application's, and only the pack of a module in there may speak for it, of that module alone. A path
     * repository is linked into vendor/, and PHP names a file by where the link leads, so each package's own
     * directory is asked too. The application may itself live in one of them, or in vendor/: a package's demo.
     */
    public function isPackageFile(string $file, string $pack): bool
    {
        if ($this->vendorDir === null) {
            return false;
        }

        $within = static fn (string $root, string $path): bool => (new VendorRoutePolicy(realpath($root) ?: $root))->isVendorFile($path);
        [$base, $vendor, $pack] = array_map(static fn (string $path): string => realpath($path) ?: $path, [$this->basePath, $this->vendorDir, $pack]);
        $ours = $within($base, $file) && ! ($within($base, $vendor) && $within($vendor, $file));

        foreach ([$vendor, ...array_column($this->installed(), 'root')] as $root) {
            if ($within($root, $file) && (! $ours || ($within($root, $pack) && ! $within($root, $base)))) {
                return true;
            }
        }

        return false;
    }

    /** @param  string  $package  the package naming the path, or '' for the project */
    private function file(mixed $path, string $root, string $package, PackOrigin $origin): PackFile|Diagnostic
    {
        $where = $package === '' ? ConfigFile::NAME : $package;
        if (! is_string($path) || $path === '') {
            return self::problem(Severity::Warning, 'pack.missing', sprintf('packs in %s holds %s where a path was expected, so it names no pack.', $where, $path === '' ? 'an empty string' : 'a '.get_debug_type($path)), $package);
        }

        $resolved = ConfinedPath::resolve($root, $path);
        if ($resolved === null) {
            return self::problem(Severity::Error, 'pack.escapes-root', sprintf('packs in %s names "%s", which is outside %s, so it was not read.', $where, $path, $package === '' ? 'the project' : 'the package'), $package);
        }
        if (! is_file($resolved)) {
            return self::problem(Severity::Warning, 'pack.missing', sprintf('packs in %s names "%s", and there is no such file.', $where, $path), $package);
        }

        $relative = ltrim(ConfinedPath::normalize($path), '/');

        return new PackFile($resolved, $package === '' ? $relative : 'vendor/'.$package.'/'.$relative, $origin);
    }

    /**
     * The installed packages that name packs, each with the directory it is installed in, by name.
     *
     * @return array<string, array{0: string, 1: mixed}>
     */
    private function packages(): array
    {
        $out = [];
        foreach ($this->installed() as $name => ['root' => $root, 'extra' => $extra]) {
            $extra = is_array($extra) ? ($extra['docuccino'] ?? null) : null;
            if (is_array($extra) && isset($extra['packs'])) {
                $out[$name] = [$root, $extra['packs']];
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /** @return array<string, array{root: string, extra: mixed}> every installed package, where one of them may name a pack */
    private function installed(): array
    {
        $composer = $this->vendorDir.'/composer';
        $bytes = $this->vendorDir === null ? false : @file_get_contents($composer.'/installed.json');
        // The file runs to megabytes and hardly any installation holds a pack, so it is parsed only for one.
        if ($bytes === false || ! str_contains($bytes, '"packs"')) {
            return [];
        }

        $installed = json_decode($bytes, true);
        $packages = is_array($installed) ? ($installed['packages'] ?? []) : [];

        $out = [];
        foreach (is_array($packages) ? $packages : [] as $package) {
            $name = is_array($package) ? ($package['name'] ?? null) : null;
            $path = is_array($package) ? ($package['install-path'] ?? null) : null;
            if (is_array($package) && is_string($name) && is_string($path)) {
                $out[$name] = ['root' => ConfinedPath::normalize(str_starts_with($path, '/') ? $path : $composer.'/'.$path), 'extra' => $package['extra'] ?? null];
            }
        }

        return $out;
    }

    private static function problem(Severity $severity, string $code, string $message, string $package): Diagnostic
    {
        $help = $package === ''
            ? 'Write the path of a .yaml or .json file relative to the project root.'
            : 'The package\'s own composer.json lists it. Report it to the package, or describe its rules in a pack of your own.';

        return $code === 'pack.escapes-root'
            ? new Diagnostic(severity: $severity, code: 'pack.escapes-root', message: $message, help: $help)
            : new Diagnostic(severity: $severity, code: 'pack.missing', message: $message, help: $help);
    }
}
