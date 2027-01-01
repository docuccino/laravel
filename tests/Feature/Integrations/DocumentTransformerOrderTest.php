<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\BuiltIn\SharedErrorResponses;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\DocumentContext;
use Docuccino\Core\Extensions\Contracts\DocumentTransformer;
use Docuccino\Core\Extensions\Document\UirDocumentDraft;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Registry\DefaultExtensions;
use Docuccino\Laravel\Registry\ExtensionRegistry;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\ConfiguredMarker;
use Docuccino\Laravel\Tests\Support\MarksLast;
use Illuminate\Routing\Router;
use Workbench\App\Http\Controllers\VersionedFormController;

/**
 * A lint reads the document as it will be emitted, so every one of them runs after anything that can
 * still change it, an application's own transformers among them. The pin is `Priorities::LAST` rather than an edge onto that one class, so a transformer
 * registered later lands ahead of the lints whatever it is called. Resolved through the real
 * {@see ExtensionRegistry}, so neither registration order nor an FQCN settles it.
 *
 * The tail is measured against `shippedLints()` rather than a list written here: a hand-kept list pins
 * only the lints it names, and a lint added outside it sat unasserted with the suite green.
 */

/** @return list<string> */
$order = static function (): array {
    $resolved = app(ExtensionRegistry::class)->resolve(app(), DefaultExtensions::all(new DocumentConfig('default', [])), []);

    return array_map(static fn (object $transformer): string => $transformer::class, $resolved->documentTransformers);
};

it('runs the document lints last, whatever else is registered', function () use ($order): void {
    $lints = shippedLints();

    // `shippedLints()` is sorted and the resolved tail is FQCN-sorted within the priority, so the two
    // lists match member for member — and the count is the slice, so neither can go stale.
    expect(array_slice($order(), -count($lints)))->toBe($lints);
});

it('runs the one transformer that changes bytes before them', function () use ($order): void {
    $before = array_slice($order(), 0, -count(shippedLints()));

    expect($before)->toContain(SharedErrorResponses::class);
});

/*
 * An author writes a transformer against the document their code makes. It finds the shared errors where they end up,
 * and the names of today whichever version the document is, and the version is then made of what it leaves.
 */
it('hands a transformer of the application today\'s document, with its errors shared', function (string $version): void {
    /** @var Router $router */
    $router = app('router');
    // Two that refuse a guest alike, which is an error to share.
    $router->get('api/versioned-forms', [VersionedFormController::class, 'index'])->middleware('auth');
    $router->get('api/versioned-forms/mine', [VersionedFormController::class, 'index'])->middleware('auth');
    app()->setBasePath(dirname(__DIR__, 3));
    bindStubEngine();
    setDocuments(['v' => [
        'info' => ['title' => 'Forms API', 'version' => $version],
        'routes' => ['include' => ['api/versioned-forms*']],
        'error_responses' => 'default',
        'api_version' => ['changes' => ['tests/Fixtures/Versioning/Chained']],
    ]]);
    $seen = new class implements DocumentTransformer
    {
        /** @var array<string, mixed> */
        public array $document = [];

        public function transform(UirDocumentDraft $document, DocumentContext $context): void
        {
            $this->document = $document->toArray();
            $changed = $this->document;
            $changed['components']['schemas']['FormData']['properties']['title']['description'] = 'Said by a transformer.';
            $document->replace($changed);
        }
    };
    Docuccino::extend($seen);

    $document = generateDocument(key: 'v')->document->toArray();
    $field = $version === '2026-06-01' ? 'name' : 'title';

    expect($seen->document['components']['responses'] ?? [])->not->toBe([])
        ->and($seen->document['components']['schemas']['FormData']['properties'])->toHaveKey('title')
        ->and($document['components']['schemas']['FormData']['properties'][$field]['description'])->toBe('Said by a transformer.');
})->with(['2026-06-01', '2026-12-01']);

it('says what a transformer asks for and does not get, in every build of the document', function (): void {
    bindStubEngine();
    Docuccino::extend(MarksLast::class);

    $reported = diagnosticsCoded(generateDocument()->diagnostics, 'extension.order-unheeded');

    expect($reported)->toHaveCount(1)
        ->and($reported[0]->message)->toContain(MarksLast::class)
        ->and(diagnosticsCoded(generateDocument()->diagnostics, 'extension.order-unheeded'))->toEqual($reported);
});

/*
 * A bundle is data, so what a transformer does is not in it. Whoever reads the document made from one is told.
 */
it('names each transformer a document made from a bundle lacks', function (): void {
    bindStubEngine();
    Docuccino::extend(new ConfiguredMarker('CHANGED'));
    Docuccino::extend(new ConfiguredMarker('CHANGED AGAIN'));

    [$json, [$direct]] = BundledBuild::collect();
    [$bundled, $diagnostics] = BundledBuild::compiled($json);
    $named = array_values(array_filter($diagnostics, static fn (array $diagnostic): bool => $diagnostic['code'] === 'facts.transformer-left-out'));

    expect(json_decode($direct, true)['info']['title'])->toBe('CHANGED AGAIN')
        ->and(json_decode($bundled, true)['info']['title'])->not->toContain('CHANGED')
        ->and($named)->toHaveCount(1)
        ->and($named[0]['message'])->toContain(ConfiguredMarker::class, 'missing');
});

it('takes one of its own that is registered again for its own', function (): void {
    Docuccino::extend(SharedErrorResponses::class);
    $resolved = app(ExtensionRegistry::class)->resolve(app(), DefaultExtensions::all(new DocumentConfig('default', [])), []);

    expect($resolved->ownTransformers)->toBe([])
        ->and($resolved->documentTransformers[1])->toBeInstanceOf(SharedErrorResponses::class);
});
