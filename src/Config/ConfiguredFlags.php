<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Config;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Lint\LintSwitches;
use Docuccino\Core\Support\ConfiguredFlag;
use Docuccino\Core\Support\Hydrate;
use Docuccino\Laravel\Registry\IntegrationToggles;
use Docuccino\Laravel\Watch\ArtisanBuildRunner;

/**
 * Every on/off switch Docuccino's own configuration carries, and the one diagnostic that says a key
 * held something else. {@see ConfiguredFlag} is the reading; this is the catalogue of what gets read,
 * and the report on what could not be.
 *
 * The catalogue is here rather than beside each reader because the readers are scattered and the
 * report is not: a switch is read where it is needed — at a container bind, inside a viewer request,
 * in a policy value object — and most of those places have nowhere to put a diagnostic. So the paths
 * and their defaults are stated once, {@see forDocument()} reports the document-scoped ones through
 * the build's config pass and {@see forInstall()} the rest alongside the engine report. The defaults
 * are load-bearing rather than a copy: {@see LintSwitches::DEFAULTS} is what the lint bindings and
 * {@see LeakageOptions} actually read, and {@see ENABLED_DEFAULT} is what the master switch reads.
 *
 * A refusal is a WARNING, on the same terms as its neighbours in {@see ConfigDiagnostics}: the build
 * did not merely ignore a switch nobody reads, it DISCARDED an instruction someone wrote — and it
 * cannot fire on anything but a value someone typed.
 *
 * @internal
 */
final class ConfiguredFlags
{
    /** The one diagnostic code for a key that holds no switch, wherever in the configuration it sits. */
    public const string CODE = 'config.not-a-switch';

    /** The master switch's default: an install that says nothing about it is on. */
    public const bool ENABLED_DEFAULT = true;

    /**
     * Switches inside a `documents.<key>` bag in `docuccino.yaml`, as dotted path => the default their
     * reader uses. `integrations.<name>.enabled` is not here: its default is per-integration and
     * {@see IntegrationToggles} owns it. `viewer.cdn` is not here because it comes out of the other
     * file — {@see VIEWER_FLAGS}.
     *
     * @var array<string, bool>
     */
    private const array DOCUMENT_FLAGS = [
        'representation.enums.components' => true,
        'representation.errors.components' => true,
        'representation.pagination.components' => true,
        'routes.include_vendor' => false,
    ];

    /**
     * Switches in the framework config's `viewer` bag, as leaf => default.
     *
     * Read off {@see DocumentConfig::$viewer} and not from the raw bag beside its neighbours, because
     * that is the one member of a document config that comes from `config/docuccino.php`
     * ({@see ViewerConfig}): a raw bag read out of `docuccino.yaml` carries no `viewer` at all, so a
     * refusal looked for there could never fire. The reported PATH still reads `viewer.cdn`, which is
     * where its author will go to fix it.
     *
     * @var array<string, bool>
     */
    private const array VIEWER_FLAGS = [
        'cdn' => false,
    ];

    /**
     * Switches outside every document in `docuccino.yaml`, as dotted path => default. The master
     * switch is not here — it belongs to the framework config — and the `lint.<rule>.enabled` family
     * is read off {@see LintSwitches::DEFAULTS}.
     *
     * @var array<string, bool>
     */
    private const array INSTALL_FLAGS = [
        'cache.enabled' => false,
    ];

    /**
     * The master switch, read the one way: absent is on, and only `false` turns it off.
     *
     * Off the FRAMEWORK's config, because the provider asks it on every application boot to decide
     * whether the viewer's routes exist at all. A switch that decides whether to wire anything up
     * cannot live in a file a boot would have to parse first.
     */
    public static function enabled(): bool
    {
        return self::read(self::framework(), 'enabled', self::ENABLED_DEFAULT)->on;
    }

    /**
     * The framework's half of the configuration. Its `enabled` is filled from `DOCUCCINO_ENABLED` by the
     * shipped file, and a cached config no longer says so, so it is always read as an environment spells it.
     *
     * @return array<string, mixed>
     */
    private static function framework(): array
    {
        /** @var array<string, mixed> $config */
        $config = (array) config('docuccino', []);

        if (array_key_exists('enabled', $config)) {
            $config['enabled'] = ConfiguredFlag::fromEnvironment($config['enabled']);
        }

        return $config;
    }

    /**
     * Every switch this document configures that holds no switch, as diagnostics — the fixed paths
     * above, the viewer's own, and one per integration bag whose default the toggle table answers.
     *
     * Two bags rather than one, because a document config is assembled from two files and only the
     * raw bag is the build's own.
     *
     * @return list<Diagnostic>
     */
    public static function forDocument(DocumentConfig $document): array
    {
        $diagnostics = [];

        foreach (self::DOCUMENT_FLAGS as $path => $default) {
            $diagnostic = self::report($document->raw, $path, $default);
            if ($diagnostic !== null) {
                $diagnostics[] = $diagnostic;
            }
        }

        foreach (self::VIEWER_FLAGS as $leaf => $default) {
            $diagnostic = self::report(['viewer' => $document->viewer], 'viewer.'.$leaf, $default);
            if ($diagnostic !== null) {
                $diagnostics[] = $diagnostic;
            }
        }

        foreach (IntegrationToggles::descriptors() as $descriptor) {
            $refusal = $document->integrationRefusal($descriptor->key, $descriptor->defaultEnabled);
            if ($refusal !== null) {
                $diagnostics[] = self::diagnostic($refusal);
            }
        }

        return $diagnostics;
    }

    /**
     * The switches outside any document: the master one, the fragment cache and every lint rule,
     * reported once per build.
     *
     * Read off TWO files, because that is where they live: the fragment cache and the lint rules are
     * build settings out of `docuccino.yaml`, while the master switch is asked on every application
     * boot and stays in the framework config. The master switch is reported FIRST — an application
     * with it off has one thing wrong with it, and that is the one.
     *
     * @return list<Diagnostic>
     */
    public static function forInstall(): array
    {
        $build = app(BuildConfig::class);
        $config = $build->all();
        $paths = self::INSTALL_FLAGS;

        // Reported as the build read it, under the name of whichever place supplied it.
        if (BuildConfig::inEnvironment(ArtisanBuildRunner::FRAGMENT_CACHE)) {
            unset($paths['cache.enabled']);
            $config[ArtisanBuildRunner::FRAGMENT_CACHE] = $build->cache()['enabled'];
            $paths[ArtisanBuildRunner::FRAGMENT_CACHE] = self::INSTALL_FLAGS['cache.enabled'];
        }

        foreach (LintSwitches::DEFAULTS as $rule => $default) {
            $paths['lint.'.$rule.'.enabled'] = $default;
        }

        $diagnostics = [];
        foreach ($paths as $path => $default) {
            $diagnostic = self::report($config, $path, $default);
            if ($diagnostic !== null) {
                $diagnostics[] = $diagnostic;
            }
        }

        $master = self::report(self::framework(), 'enabled', self::ENABLED_DEFAULT);

        return $master === null ? $diagnostics : [$master, ...$diagnostics];
    }

    /**
     * The refusal at one dotted path, or null when the key holds a switch (or nothing).
     *
     * @param  array<string, mixed>  $config
     */
    private static function report(array $config, string $path, bool $default): ?Diagnostic
    {
        $refusal = self::read($config, $path, $default)->refusal($path);

        return $refusal === null ? null : self::diagnostic($refusal);
    }

    /**
     * One reading of a DOTTED path: walk down to the bag the leaf sits in, then read the leaf.
     *
     * @param  array<string, mixed>  $config
     */
    private static function read(array $config, string $path, bool $default): ConfiguredFlag
    {
        $segments = explode('.', $path);
        $leaf = (string) array_pop($segments);

        $bag = $config;
        foreach ($segments as $segment) {
            $bag = Hydrate::map($bag[$segment] ?? null);
        }

        return ConfiguredFlag::read($bag, $leaf, $default);
    }

    private static function diagnostic(string $refusal): Diagnostic
    {
        return new Diagnostic(
            severity: Severity::Warning,
            code: self::CODE,
            message: $refusal,
            help: ConfiguredFlag::HELP,
        );
    }
}
