<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Laravel\Config\BuildConfig;
use Docuccino\Laravel\Config\ConfigSplit;
use Docuccino\Laravel\Pipeline\DocumentBuilder;
use Docuccino\Laravel\Tests\Support\BuildSettings;
use Docuccino\Laravel\Tests\Support\FrameworkConfig;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;

/**
 * What the build says about the two configuration files, whose severity is the SITUATION and not the
 * keys: an application with build settings in `config/docuccino.php` and no `docuccino.yaml` has not
 * been migrated and gets an error, one that has both gets a warning naming what to delete, and one
 * that configures nothing at all gets silence.
 *
 * Both directions of the document-id comparison are exercised here, including the silent one. The
 * silence is load-bearing rather than an omission: a document with no viewer is an export-only
 * document, and if both directions fired, one renamed id would produce two diagnostics pointing
 * opposite ways.
 */
function configSplitDiagnostics(string $code): array
{
    bindStubEngine();

    return diagnosticsCoded(
        app(DocumentBuilder::class)->build('default', WorkbenchEngine::make())->diagnostics,
        $code,
    );
}

// --- Migration: no docuccino.yaml, and build settings left in the framework config -----------------

it('refuses to build an application whose settings are all still in the framework config', function (): void {
    BuildSettings::none();
    config()->set('docuccino.documents.default.routes.include', ['api/*']);
    config()->set('docuccino.lint.tags.enabled', true);

    $errors = configSplitDiagnostics('config.not-migrated');

    expect($errors)->toHaveCount(1)
        ->and($errors[0]->severity)->toBe(Severity::Error)
        // An error, not a warning: a document built from defaults here would be plausible AND wrong —
        // the routes, the info and the security this application configured are silently gone.
        ->and($errors[0]->message)->toContain('There is no docuccino.yaml')
        ->and($errors[0]->message)->toContain('2 settings the build no longer reads')
        ->and($errors[0]->message)->toContain('documents.default.routes')
        ->and($errors[0]->message)->toContain('lint')
        // The remedy is the move itself, named as a move: `docuccino:install` publishes a file with
        // none of these in it, so pointing at it here would answer with the wrong document.
        ->and($errors[0]->help)->toContain('Write the settings you still want into docuccino.yaml')
        ->and($errors[0]->help)->toContain('delete them from config/docuccino.php');
});

it('names the two files one report each, not one per key, and counts what it does not name', function (): void {
    BuildSettings::none();

    // Twelve settings, which is an ordinary size for an application mid-migration and four more than
    // a sentence-embedded list will name.
    foreach (['info', 'servers', 'routes', 'security', 'error_responses', 'tags', 'content', 'overlays', 'representation', 'versioning', 'integrations', 'export'] as $key) {
        config()->set('docuccino.documents.default.'.$key, []);
    }

    $errors = configSplitDiagnostics('config.not-migrated');

    expect($errors)->toHaveCount(1)
        ->and($errors[0]->message)->toContain('12 settings')
        ->and($errors[0]->message)->toContain('and 4 more')
        // Name order, so the list is the same list however the file happens to be arranged.
        ->and($errors[0]->message)->toContain('documents.default.content, documents.default.error_responses');
});

// --- Leftovers: docuccino.yaml is there, and the framework config still carries build settings ------

it('warns that build settings beside a configuration file were ignored', function (): void {
    config()->set('docuccino.lint.descriptions.enabled', true);

    $warnings = configSplitDiagnostics('config.stale-php-keys');

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]->severity)->toBe(Severity::Warning)
        ->and($warnings[0]->message)->toContain('1 setting the build does not read')
        ->and($warnings[0]->message)->toContain('lint')
        ->and($warnings[0]->help)->toContain('Nothing there is merged over docuccino.yaml');
});

it('says a removed setting is gone, and never to move it', function (): void {
    config()->set('docuccino.on_route_error', 'omit');

    $warnings = configSplitDiagnostics('config.stale-php-keys');

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]->message)->toContain('sets on_route_error, which is no longer a setting')
        ->and($warnings[0]->help)->toBe('Delete it from config/docuccino.php.')
        ->and(ConfigSplit::staleKeys())->toBe([]);
});

it('really does not read them', function (): void {
    // The warning's whole claim. `descriptions` is off in the shipped file, and turning it on in the
    // framework config has to change nothing — a merge layer would show up here as a lint report.
    config()->set('docuccino.lint.descriptions.enabled', true);

    bindStubEngine();
    $result = app(DocumentBuilder::class)->build('default', WorkbenchEngine::make());

    expect(diagnosticsCoded($result->diagnostics, 'lint.missing-description'))->toBe([]);
});

it('says nothing about a framework config trimmed to what the framework reads', function (): void {
    // Exactly the shape the shipped file will have: the master switch, viewer wiring, the cache store.
    config()->set('docuccino', [
        'enabled' => true,
        'documents' => ['default' => ['viewer' => ['route' => '/docs/api']]],
        'cache' => ['store' => null],
    ]);

    expect(ConfigSplit::staleKeys())->toBe([])
        ->and(configSplitDiagnostics('config.stale-php-keys'))->toBe([])
        ->and(configSplitDiagnostics('config.not-migrated'))->toBe([]);
});

it('names every build setting a populated framework config holds, and none the framework keeps', function (): void {
    // What the report and `docuccino:install` both print as the COMPLETE list of what to move, read
    // against a `config/docuccino.php` of the shape the last release shipped — every build setting set,
    // and a document carrying nothing but a viewer. A key this misses is a setting its author is never
    // told about and silently stops having.
    //
    // Stated independently of the split: the framework's three keys are written out, and everything
    // else in the file at the depth they are decided at is a build key. A guard that asked ConfigSplit
    // which keys it owns would agree with whatever it answered.
    BuildSettings::none();
    config()->set('docuccino', FrameworkConfig::populated());

    $expected = [];
    foreach (FrameworkConfig::populated() as $key => $value) {
        if ($key === 'enabled') {
            continue;
        }

        if ($key === 'cache') {
            foreach (array_keys((array) $value) as $inner) {
                if ($inner !== 'store') {
                    $expected[] = 'cache.'.$inner;
                }
            }

            continue;
        }

        if ($key === 'documents') {
            foreach ((array) $value as $document => $bag) {
                foreach (array_keys((array) $bag) as $inner) {
                    if ($inner !== 'viewer') {
                        $expected[] = 'documents.'.$document.'.'.$inner;
                    }
                }
            }

            continue;
        }

        $expected[] = $key;
    }

    sort($expected, SORT_STRING);

    expect(ConfigSplit::staleKeys())->toBe($expected)
        // A corpus that stopped holding build settings would make the comparison above vacuous.
        ->and(count($expected))->toBeGreaterThan(10);
});

it('reports the file, then its unknown keys, then its refused types, then the split', function (): void {
    // A reader fixes these top down, so what explains the rest comes first: a value the file could not carry,
    // a key nothing reads and so has no type to refuse, a key read and refused, and only then the other file.
    // Written in the file in the opposite order, so the report is not merely repeating it.
    BuildSettings::yaml(<<<'YAML'
        engine:
          workers: many
        documnts: {}
        documents:
          default:
            representation:
              examples:
                formats: { ratio: .nan }
        YAML);
    config()->set('docuccino.lint.descriptions.enabled', true);
    config()->set('docuccino.documents.ghost.viewer.route', '/docs/ghost');

    expect(array_column(app(BuildConfig::class)->diagnostics(), 'code'))->toBe([
        'config.value-not-finite',
        'config.unknown-setting',
        'config.value-type',
        'config.stale-php-keys',
        'config.viewer-orphan',
    ]);
});

it('publishes the four codes this file names, under those names', function (): void {
    // The codes are written out as literals above, because a diagnostic code is a published contract:
    // an application accepts one by name in `diagnostics.accept`, and the reference page has a row per
    // name. This is the one place the literals and the constants are held together.
    expect([
        ConfigSplit::NOT_MIGRATED,
        ConfigSplit::STALE_KEYS,
        ConfigSplit::VIEWER_ORPHAN,
        ConfigSplit::VIEWER_COLLISION,
    ])->toBe([
        'config.not-migrated',
        'config.stale-php-keys',
        'config.viewer-orphan',
        'config.viewer-route-collision',
    ]);
});

it('leaves the whole suite standing on the split ConfigSplit describes', function (): void {
    // The suite boots on the shipped `config/docuccino.php` untouched, so this asks the real reader
    // about the real file: a build key back in it would make every test in the suite report a warning
    // none of them is about. Stated literally, because a guard that asked ConfigSplit what it owns
    // would agree with a bug that widened it. This is also the one assertion that a DEFAULT INSTALL is
    // silent — the shipped framework config trips neither of the two migration diagnostics.
    expect(ConfigSplit::FRAMEWORK_KEYS)->toBe(['enabled', 'cache.store', 'documents.*.viewer'])
        ->and(ConfigSplit::staleKeys())->toBe([]);
});

// --- A shared namespace: the application's own keys in config/docuccino.php ------------------------

it('leaves an application its own keys in config/docuccino.php, beside a configuration file or without one', function (): void {
    // `docuccino` is an ordinary config file name, and an application may keep settings of its own in
    // it. The package reads only its own keys there, so a key that names no build setting was never one
    // the build ignored: reporting it tells its author to delete settings their application reads, and
    // without a docuccino.yaml the refusal stops every build of an application that configured nothing.
    config()->set('docuccino.links', ['github' => 'https://example.test']);
    config()->set('docuccino.cache.ttl', 60);
    config()->set('docuccino.documents.default.label', 'API');

    expect(ConfigSplit::staleKeys())->toBe([])
        ->and(configSplitDiagnostics('config.stale-php-keys'))->toBe([]);

    BuildSettings::none();

    expect(ConfigSplit::notMigrated(app(BuildConfig::class)))->toBeNull()
        ->and(configSplitDiagnostics('config.not-migrated'))->toBe([]);
});

it('still names the build settings beside an application\'s own keys', function (): void {
    // The warning exists for settings the framework file used to carry, renamed and removed ones
    // included: each sat inside a section docuccino.yaml still declares, so the section is named.
    config()->set('docuccino.links', ['github' => 'https://example.test']);
    config()->set('docuccino.engine.neon', 'phpstan.neon');
    config()->set('docuccino.documents.default.security.auto_detect_middleware', 'auth*');
    config()->set('docuccino.documents.default.representation.lists', 'array');
    config()->set('docuccino.documents.default.routes.closure', null);

    expect(ConfigSplit::staleKeys())->toBe([
        'documents.default.representation',
        'documents.default.routes',
        'documents.default.security',
        'engine',
    ]);
});

// --- Zero configuration: neither file says anything ------------------------------------------------

it('says nothing at all about an application that configures nothing', function (): void {
    BuildSettings::none();
    config()->set('docuccino', []);

    bindStubEngine();
    $result = app(DocumentBuilder::class)->build('default', WorkbenchEngine::make());

    // No configuration is a supported state, and a fresh install would otherwise meet a diagnostic
    // about a file it has no reason to have written yet.
    expect(diagnosticsCoded($result->diagnostics, 'config.not-migrated'))->toBe([])
        ->and(diagnosticsCoded($result->diagnostics, 'config.stale-php-keys'))->toBe([])
        ->and(diagnosticsCoded($result->diagnostics, 'config.viewer-orphan'))->toBe([]);
});

// --- The two files keyed by the same document ids --------------------------------------------------

it('warns about a viewer configured for a document the build does not define', function (): void {
    config()->set('docuccino.documents.admin.viewer', ['route' => '/docs/admin']);

    $warnings = configSplitDiagnostics('config.viewer-orphan');

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]->severity)->toBe(Severity::Warning)
        ->and($warnings[0]->message)->toContain('1 document docuccino.yaml does not define')
        ->and($warnings[0]->message)->toContain('admin')
        // Boot cannot know, so it registers the routes and the request is what fails. This is the only
        // place that can say so before somebody clicks the link.
        ->and($warnings[0]->message)->toContain('every request to them fails');
});

it('says the default viewer is the one serving a document the build does not define', function (): void {
    // With no `documents` of the application's own, the framework merges the shipped map in, so the
    // default viewer's routes are registered for a `default` document. A file naming its documents
    // otherwise leaves those routes failing every request, which is worth saying, but the viewer is
    // nothing its author wrote: the remedy is to say which viewers they want, not to delete an entry
    // their config/docuccino.php does not have.
    BuildSettings::set('documents', ['people' => ['info' => ['title' => 'People', 'version' => '1.0.0']]]);

    bindStubEngine();
    $warnings = diagnosticsCoded(
        app(DocumentBuilder::class)->build('people', WorkbenchEngine::make())->diagnostics,
        'config.viewer-orphan',
    );

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]->message)->toContain('The default viewer serves a document named default')
        ->and($warnings[0]->message)->not->toContain('config/docuccino.php configures')
        ->and($warnings[0]->help)->toContain("'documents' => [] serves none");
});

it('escapes the route it says two documents collide on', function (): void {
    // The route is the application's own text, and a diagnostic message is not only printed: a build
    // diagnostic reaches `x-docuccino.diagnostics` in the emitted document, where a `jq -r` re-arms an
    // escape sequence that survived as bytes. The two document names in the same sentence go through
    // `NameList`, which escapes them — this one sat raw between them.
    config()->set('docuccino.documents', [
        'default' => ['viewer' => ['route' => "docs\x1b[31m/api"]],
        'admin' => ['viewer' => ['route' => "docs\x1b[31m/api"]],
    ]);
    BuildSettings::set('documents.admin', ['info' => ['title' => 'Admin', 'version' => '1.0.0']]);

    $warnings = configSplitDiagnostics('config.viewer-route-collision');

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]->message)->not->toContain("\x1b")
        ->and($warnings[0]->message)->toContain('\x1B')
        // And a route with nothing to escape still reads as the author wrote it, or the report names a
        // setting nobody can find.
        ->and($warnings[0]->message)->toContain('/api');
});

it('says nothing about a document that configures no viewer, which is an ordinary shape', function (): void {
    BuildSettings::set('documents.exports-only', ['info' => ['title' => 'Exports', 'version' => '1.0.0']]);

    // The silence is deliberate. An export-only document has no page, and if this direction fired too,
    // renaming one document id would produce two diagnostics pointing opposite ways.
    expect(configSplitDiagnostics('config.viewer-orphan'))->toBe([]);
});

it('warns when two documents claim one viewer route', function (): void {
    config()->set('docuccino.documents', [
        'default' => ['viewer' => ['route' => '/docs/api']],
        'admin' => ['viewer' => ['route' => 'docs/api']],
    ]);
    BuildSettings::set('documents.admin', ['info' => ['title' => 'Admin', 'version' => '1.0.0']]);

    $warnings = configSplitDiagnostics('config.viewer-route-collision');

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]->severity)->toBe(Severity::Warning)
        // Both spellings of one route collide: the framework registers `/docs/api` either way, and
        // keeps only the last of the two.
        ->and($warnings[0]->message)->toContain('/docs/api')
        ->and($warnings[0]->message)->toContain('default, admin')
        ->and($warnings[0]->message)->toContain('keeps only the last one registered');
});

it('says nothing when every viewer route is its own', function (): void {
    config()->set('docuccino.documents', [
        'default' => ['viewer' => ['route' => '/docs/api']],
        'admin' => ['viewer' => ['route' => '/docs/admin']],
    ]);
    BuildSettings::set('documents.admin', ['info' => ['title' => 'Admin', 'version' => '1.0.0']]);

    expect(configSplitDiagnostics('config.viewer-route-collision'))->toBe([]);
});
