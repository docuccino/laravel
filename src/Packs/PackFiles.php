<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Packs;

use Docuccino\Core\Config\ConfigFile;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Packs\PackFile;
use Docuccino\Core\Packs\PackOrigin;
use Docuccino\Core\Support\ConfinedPath;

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
        if ($this->vendorDir === null) {
            return [];
        }

        $composer = $this->vendorDir.'/composer';
        $bytes = @file_get_contents($composer.'/installed.json');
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
            $extra = is_array($package) && is_array($package['extra'] ?? null) ? ($package['extra']['docuccino'] ?? null) : null;
            if (is_string($name) && is_string($path) && is_array($extra) && isset($extra['packs'])) {
                $out[$name] = [ConfinedPath::normalize(str_starts_with($path, '/') ? $path : $composer.'/'.$path), $extra['packs']];
            }
        }
        ksort($out, SORT_STRING);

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
