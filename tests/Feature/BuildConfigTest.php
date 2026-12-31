<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\WorkerCount;
use Docuccino\Laravel\Config\BuildConfig;
use Docuccino\Laravel\Config\ConfiguredFlags;
use Docuccino\Laravel\Config\ConfiguredKeywords;
use Docuccino\Laravel\Config\ConfiguredShapes;
use Docuccino\Laravel\Config\DeclaredSettings;
use Docuccino\Laravel\Config\UnknownSettings;
use Docuccino\Laravel\Config\UnusableRouteFilterException;
use Docuccino\Laravel\Config\ViewerConfig;
use Docuccino\Laravel\Engine\TypeEngineMode;
use Docuccino\Laravel\Pipeline\DocumentBuilder;
use Docuccino\Laravel\Pipeline\FragmentStore;
use Docuccino\Laravel\Tests\Support\BuildSettings;
use Docuccino\Laravel\Tests\Support\SettingReadingTransformer;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Docuccino\Laravel\Watch\ArtisanBuildRunner;

/*
 * The adapter reading `docuccino.yaml`: that a build's report carries what the READER refused as well
 * as what the build itself found, and that the two environment variables which used to be `env()`
 * calls in the framework config still override the one setting each.
 */

/**
 * Set one environment variable for the body and take it away again, whatever the body does. A leaked
 * variable is not a tidiness problem here: the next test in this file reads the same two names, and
 * would be answering the last one's question.
 */
function withDocuccinoEnv(string $name, string $value, Closure $body): void
{
    putenv($name.'='.$value);

    try {
        $body();
    } finally {
        putenv($name);
    }
}

it('reports what the configuration reader refused, in the build that read it', function (): void {
    // A refusal is only useful where somebody sees it, and nothing at a container bind has anywhere to
    // put one. `1.10` is the canonical case: YAML reads it as the float 1.1, and a converting reader
    // would publish "1.1" — a different version number in whatever client is generated from this.
    BuildSettings::yaml(<<<'YAML'
        documents:
          default:
            info:
              title: 'Forms API'
              version: 1.10
            routes:
              include: ['api/forms']
        YAML);

    bindStubEngine();
    $result = app(DocumentBuilder::class)->build('default', WorkbenchEngine::make());
    $refusals = diagnosticsCoded($result->diagnostics, 'config.value-type');

    expect($refusals)->toHaveCount(1)
        ->and($refusals[0]->severity)->toBe(Severity::Warning)
        ->and($refusals[0]->message)->toContain('documents.default.info.version')
        ->and($refusals[0]->help)->toContain('Quote it')
        // And the document says the default rather than the number the parser made up.
        ->and($result->document->toArray()['info']['version'] ?? null)->toBe('1.0.0');
});

// --- A key that holds something other than what the file declares ------------------------------

/**
 * Every key the shipped file declares, as one row each: the whole domain, so nothing can fall between
 * a key this pass asks about and one it deliberately says nothing about.
 *
 * @return array<string, array{string}>
 */
function declaredKeys(): array
{
    return array_combine(
        DeclaredSettings::shipped(),
        array_map(static fn (string $path): array => [$path], DeclaredSettings::shipped()),
    );
}

/** A value of the wrong shape for `$path`, so writing it there is always a defect. */
function wrongShapeFor(string $path): mixed
{
    // Text for anything that takes a collection or a number, a boolean for anything that takes text,
    // and the trap spelling for a switch: YAML reads `yes` as the STRING "yes", not as true.
    return match (DeclaredSettings::valueTypes()[$path] ?? null) {
        DeclaredSettings::TEXT => true,
        DeclaredSettings::SWITCH_TYPE => 'yes',
        default => 'nope',
    };
}

/**
 * Whether `$path` addresses an entry of a list rather than a key an author writes.
 *
 * Off the product's own reading rather than restated here: `config.unknown-setting` asks the same
 * question to decide whether a help may name a path as a place to indent a block into, and two
 * spellings of "which `*` is an index" would let this selector and that answer drift apart.
 */
function isListEntry(string $path): bool
{
    return DeclaredSettings::addressesListEntry($path);
}

/** Whether `$path` sits below a subtree whose member names are the author's. */
function isBelowAuthorKeyed(string $path): bool
{
    foreach (ConfiguredShapes::AUTHOR_KEYED as $open) {
        if (str_starts_with($path, $open.'.')) {
            return true;
        }
    }

    return false;
}

it('refuses a declared key holding the wrong shape, over every key the shipped file declares', function (string $path): void {
    // The same ground ConfigFile refuses a whole FILE that is not a map on: the build would otherwise
    // run on every default and produce a plausible document, so the author's file looks applied and is
    // not. It does not weaken further down the tree, and `routes` is where it bites hardest — a glob
    // written at the section OR at `include` leaves no route filter at all, and the author who wrote a
    // filter gets every route in the application.
    //
    // Over the declared set rather than a sample of it, because a key added to the shipped file and not
    // to whatever asks about it would go straight back to degrading in silence. Each row states its own
    // expectation, so a key that owes no refusal says so here rather than falling in a gap.
    BuildSettings::only($path, wrongShapeFor($path));
    bindStubEngine();

    try {
        $diagnostics = app(DocumentBuilder::class)->build('default', WorkbenchEngine::make())->diagnostics;
    } catch (UnusableRouteFilterException $refused) {
        // Some configuration stops the run outright rather than warning: the route set you would get
        // by skipping a filter you explicitly wrote is a superset of the one you narrowed to. That is
        // a report too, and a louder one, so it settles the row.
        expect($refused->diagnostic->code)->toBe('config.route-filter-unusable');

        return;
    }

    $refusals = diagnosticsCoded($diagnostics, 'config.value-type');
    $named = str_replace('*', 'default', $path);
    $type = DeclaredSettings::valueTypes()[$path] ?? null;

    // A list ENTRY is not a key, nothing below an author-keyed subtree is ours to judge, and the keys
    // in UNSHAPED each carry their reason there. None of the three owes a type refusal.
    if (isListEntry($path) || isBelowAuthorKeyed($path) || array_key_exists($path, ConfiguredShapes::UNSHAPED)) {
        expect($refusals)->toBe([]);

        return;
    }

    // A closed-set keyword is the same: one reading, one report, and the report names the set the
    // value missed rather than the type it was — which is the more useful of the two, so the shape
    // pass stands aside for it.
    if (array_key_exists($path, ConfiguredKeywords::catalogue(ViewerConfig::KEYWORDS))) {
        expect($refusals)->toBe([])
            ->and(diagnosticsCoded($diagnostics, ConfiguredKeywords::CODE))->toHaveCount(1);

        return;
    }

    // A switch has one reading and one report wherever it sits, so a second one would be a second line
    // to fix for one mistake.
    if ($type === DeclaredSettings::SWITCH_TYPE) {
        expect($refusals)->toBe([])
            ->and(diagnosticsCoded($diagnostics, ConfiguredFlags::CODE))->toHaveCount(1);

        return;
    }

    // A bag's keys are the author's, and a key the file ships as `null` states no type — there is
    // nothing to hold either to.
    if (in_array($type, [DeclaredSettings::BAG, DeclaredSettings::NONE], true)) {
        expect($refusals)->toBe([]);

        return;
    }

    expect($refusals)->toHaveCount(1)
        ->and($refusals[0]->severity)->toBe(Severity::Warning)
        ->and($refusals[0]->message)->toStartWith($named.' is ')
        ->and($refusals[0]->message)->toContain(match (true) {
            in_array($path, DeclaredSettings::sections(), true) => 'the setting takes a map of settings',
            $type === DeclaredSettings::TEXT => 'the setting takes text',
            $type === DeclaredSettings::NUMBER => 'the setting takes a whole number',
            default => 'the setting takes a list',
        });

    // What a refusal says is used instead is checkable, so it is checked where it is not the built-in
    // default: a worker count the build cannot read builds in one process — the off switch fails closed —
    // stated here and held against what the count is worked out as, rather than asked of the code.
    if ($path === 'engine.workers') {
        expect($refusals[0]->message)->toEndWith('— 1 is used instead.')
            ->and(WorkerCount::of(wrongShapeFor($path)))->toBe(1);
    }
})->with(declaredKeys());

it('reads what it asks about off the shipped file, by shape', function (): void {
    // The dataset above is only worth what this answers, so a plausible minimum stands beside it: a
    // reader that stopped recognising shapes would leave every row of it vacuous and green.
    //
    // The rules are written out rather than read back off the file. A SECTION is a map with keys under
    // it; a list holds entries and contributes the same `*` segment a keyed map does, so a set derived
    // from the dotted paths alone would demand a map where the shipped file itself shows a list. A
    // VALUE takes the shape the file writes there, and the two empty collections are the pair that
    // cannot be told apart once parsed — `exclude: []` is a list and `map: {}` is a bag.
    expect(count(DeclaredSettings::sections()))->toBeGreaterThan(40)
        ->and(count(DeclaredSettings::values()))->toBeGreaterThan(80)
        ->and(DeclaredSettings::sections())
        ->toContain('documents.*.routes')
        ->toContain('documents.*.security')
        ->toContain('lint.leakage')
        ->toContain('documents.*.integrations.query_builder')
        ->not->toContain('documents.*.export.targets')
        ->not->toContain('documents.*.tags.definitions')
        ->not->toContain('documents.*.routes.include')
        ->not->toContain('cache.enabled');

    $types = DeclaredSettings::valueTypes();

    expect($types['documents.*.routes.include'] ?? null)->toBe(DeclaredSettings::LIST)
        ->and($types['documents.*.routes.exclude'] ?? null)->toBe(DeclaredSettings::LIST)
        ->and($types['documents.*.export.targets'] ?? null)->toBe(DeclaredSettings::LIST)
        ->and($types['documents.*.tags.map'] ?? null)->toBe(DeclaredSettings::BAG)
        ->and($types['engine.mode'] ?? null)->toBe(DeclaredSettings::TEXT)
        ->and($types['lint.leakage.enabled'] ?? null)->toBe(DeclaredSettings::SWITCH_TYPE)
        ->and($types['cache.path'] ?? null)->toBe(DeclaredSettings::NONE);

    // Two whole numbers: one inside a list ENTRY, which no key addresses, and `engine.workers`, which the
    // dataset above holds to its refusal. Stated here rather than assumed: a third appearing is one more
    // row of that dataset, and this is what says the arm asking it exists.
    expect(array_keys(array_filter($types, static fn (string $type): bool => $type === DeclaredSettings::NUMBER)))
        ->toBe(['documents.*.tags.definitions.*.weight', 'engine.workers']);

    // A named fallback for a key that is no whole number the pass asks would never be named at all.
    foreach (array_keys(ConfiguredShapes::REFUSED_NUMBERS) as $path) {
        expect($types[$path] ?? null)->toBe(DeclaredSettings::NUMBER);
    }

    // The refusal names a number the build works out elsewhere, so the two are held together here.
    expect(ConfiguredShapes::REFUSED_NUMBERS)->toBe(['engine.workers' => WorkerCount::UNUSABLE]);
});

it('splits the declared surface in two with nothing over and nothing in between', function (): void {
    // Two guards side by side cover their two subsets and nothing between them, so the union is what
    // is asserted: every key the file declares is either a section or a value, and none is both.
    $sections = DeclaredSettings::sections();
    $values = DeclaredSettings::values();

    expect(array_intersect($sections, $values))->toBe([])
        ->and(count($sections) + count($values))->toBe(count(DeclaredSettings::shipped()))
        // And every value carries a type, so no key is silent for want of an answer.
        ->and(array_keys(DeclaredSettings::valueTypes()))->toEqualCanonicalizing($values);
});

it('says nothing about only the keys it names, and names only real ones', function (): void {
    // A table entry that stopped naming a real key would excuse nothing while still reading as a
    // considered decision, and an author-keyed subtree has to be one this pass would otherwise walk
    // into — every one of them is a section of ours holding names of theirs.
    expect(array_keys(ConfiguredShapes::UNSHAPED))->each->toBeIn(DeclaredSettings::shipped())
        ->and(ConfiguredShapes::AUTHOR_KEYED)->each->toBeIn(UnknownSettings::OPEN);

    foreach (ConfiguredShapes::AUTHOR_KEYED as $open) {
        expect($open)->toBeIn(DeclaredSettings::sections());
    }
});

it('leaves a closed-set keyword to the reader that names the set, and asks the rest', function (): void {
    // The shape pass skips the keyword catalogue rather than listing those keys, so the skip is held to
    // still matching something: a catalogue that stopped naming declared paths would put every keyword
    // setting back under a second reader, and one line to fix would be reported twice under two codes.
    $keywords = array_keys(ConfiguredKeywords::catalogue(ViewerConfig::KEYWORDS));
    $declared = array_intersect($keywords, DeclaredSettings::shipped());

    expect(count($declared))->toBeGreaterThanOrEqual(7)
        // And no key is claimed by two tables at once, which would make which one wins an accident.
        ->and(array_intersect($keywords, array_keys(ConfiguredShapes::UNSHAPED)))->toBe([]);

    // Every one of them is a key the pass would otherwise have asked, so the skip is load-bearing
    // rather than decorative.
    $types = DeclaredSettings::valueTypes();
    foreach ($declared as $path) {
        expect($types[$path] ?? null)->toBeIn([DeclaredSettings::TEXT, DeclaredSettings::LIST]);
    }
});

it('reports a key once, however many readers walk through it', function (): void {
    // `documents.default` is asked about by the shape pass, and every setting the build reads under it
    // walks through the same key. One defect is one line to go and fix.
    BuildSettings::yaml("documents:\n  default: 'nope'\n");
    bindStubEngine();

    $result = app(DocumentBuilder::class)->build('default', WorkbenchEngine::make());

    expect(diagnosticsCoded($result->diagnostics, 'config.value-type'))->toHaveCount(1)
        // And the document says the defaults, which is what the refusal claims was used instead.
        ->and($result->document->toArray()['info']['title'] ?? null)->toBe('API Documentation');
});

it('names the route filter it dropped, at the key that names it', function (): void {
    // The one row of the table above whose remedy is louder than a warning: a filter that cannot be
    // applied stops the run, because the route set you would get by skipping it is a superset you
    // explicitly narrowed. So the shape pass says nothing and this is what a reader sees instead.
    BuildSettings::only('documents.default.routes.filter', true);
    bindStubEngine();

    expect(fn (): mixed => app(DocumentBuilder::class)->build('default', WorkbenchEngine::make()))
        ->toThrow(UnusableRouteFilterException::class);
});

it('reports a setting refused while the build ran, not only the ones read before it', function (): void {
    // A setting is refused where it is READ, and an extension's hooks run inside the build. Collected
    // before generating, the report was missing exactly the refusals the build itself provoked — the
    // same shape as a diagnostic raised while building and lost on a warm cache hit, one layer out.
    BuildSettings::set('extensions', [SettingReadingTransformer::class]);
    BuildSettings::set(SettingReadingTransformer::SETTING, true);
    bindStubEngine();

    $refusals = diagnosticsCoded(
        app(DocumentBuilder::class)->build('default', WorkbenchEngine::make())->diagnostics,
        'config.value-type',
    );

    expect($refusals)->toHaveCount(1)
        ->and($refusals[0]->message)->toStartWith(SettingReadingTransformer::SETTING.' is the boolean true, ');
});

it('reports a configuration file that is not a map at all', function (): void {
    BuildSettings::yaml("- documents\n- lint\n");

    bindStubEngine();
    $result = app(DocumentBuilder::class)->build('default', WorkbenchEngine::make());

    expect(diagnosticsCoded($result->diagnostics, 'config.file-not-a-map'))->toHaveCount(1);
});

it('refuses a documents section written as a list rather than inventing documents from it', function (): void {
    BuildSettings::yaml(<<<'YAML'
        documents:
          - default
        YAML);

    expect(app(BuildConfig::class)->documents())->toBe([])
        ->and(app(BuildConfig::class)->values()->diagnostics()[0]->message)
        ->toContain('documents is a list, where the setting takes a map of settings');
});

// --- The two environment levers -------------------------------------------------------------------

it('lets the environment override the one setting each variable names, and nothing else', function (): void {
    // The closed list, stated literally: a run has an opinion about these two, and everything else
    // belongs in the file where it can be reviewed and committed.
    expect(BuildConfig::ENV_OVERRIDES)->toBe([
        'DOCUCCINO_ENGINE' => 'engine.mode',
        'DOCUCCINO_FRAGMENT_CACHE' => 'cache.enabled',
    ]);
});

it('switches inference off from the environment, in the spelling the diagnostics ask for', function (): void {
    // Four diagnostics' help text tells a reader to set this, and the framework reads the word `null`
    // as PHP null — so a lever that passed that through would leave the mode unrecognised while every
    // one of those four sentences claimed otherwise.
    BuildSettings::set('engine.mode', 'in-process');

    withDocuccinoEnv(BuildConfig::ENGINE_MODE, 'null', function (): void {
        expect(app(BuildConfig::class)->engine()['mode'])->toBe(TypeEngineMode::Null->value);
    });
});

it('turns the fragment cache on from the environment, which is how a watch session does it', function (): void {
    // `docuccino:watch` sets this for the builds it drives rather than editing anybody's file.
    BuildSettings::set('cache.enabled', false);

    withDocuccinoEnv(ArtisanBuildRunner::FRAGMENT_CACHE, 'true', function (): void {
        expect(app(BuildConfig::class)->cache()['enabled'])->toBeTrue();
    });
});

it('leaves the file alone when the environment says nothing', function (): void {
    BuildSettings::set('engine.mode', 'null');
    BuildSettings::set('cache.enabled', true);

    expect(app(BuildConfig::class)->engine()['mode'])->toBe('null')
        ->and(app(BuildConfig::class)->cache()['enabled'])->toBeTrue();
});

it('reads the fragment cache switch as an environment spells one, whatever the file says', function (string $value, bool $on): void {
    BuildSettings::set('cache.enabled', ! $on);
    bindStubEngine();

    withDocuccinoEnv(ArtisanBuildRunner::FRAGMENT_CACHE, $value, function () use ($on): void {
        expect(app(FragmentStore::class)->enabled)->toBe($on)
            ->and(diagnosticsCoded(ConfiguredFlags::forInstall(), ConfiguredFlags::CODE))->toBe([]);
    });
})->with([
    'true' => ['true', true],
    '1' => ['1', true],
    'on' => ['on', true],
    'yes' => ['yes', true],
    'ON, in capitals' => ['ON', true],
    'false' => ['false', false],
    '0' => ['0', false],
    'off' => ['off', false],
    'no' => ['no', false],
]);

it('refuses a fragment cache variable that spells no switch, and names the variable', function (string $value): void {
    // The file's own value is fine, so a report naming `cache.enabled` would send its reader to the wrong place.
    BuildSettings::set('cache.enabled', true);
    bindStubEngine();

    withDocuccinoEnv(ArtisanBuildRunner::FRAGMENT_CACHE, $value, function (): void {
        $refusals = diagnosticsCoded(
            app(DocumentBuilder::class)->build('default', WorkbenchEngine::make())->diagnostics,
            ConfiguredFlags::CODE,
        );

        expect(app(FragmentStore::class)->enabled)->toBeFalse()
            ->and($refusals)->toHaveCount(1)
            ->and($refusals[0]->message)->toStartWith('DOCUCCINO_FRAGMENT_CACHE is ')
            ->and($refusals[0]->message)->toEndWith('read as false, its default.');
    });
})->with(['enabled', '2', '', ' ']);

it('keeps the file strict where the environment is not', function (): void {
    BuildSettings::set('cache.enabled', '1');

    expect(app(FragmentStore::class)->enabled)->toBeFalse()
        ->and(ConfiguredFlags::forInstall()[0]->message)->toStartWith('cache.enabled is string');
});

it('reports an engine mode the environment spelled as a switch', function (string $value): void {
    bindStubEngine();

    withDocuccinoEnv(BuildConfig::ENGINE_MODE, $value, function (): void {
        $diagnostics = app(DocumentBuilder::class)->build('default', app(TypeEngine::class))->diagnostics;

        expect(diagnosticsCoded($diagnostics, 'engine.mode-unknown'))->toHaveCount(1);
    });
})->with(['0', 'off', 'false']);
