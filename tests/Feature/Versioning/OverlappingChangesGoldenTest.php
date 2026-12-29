<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Emit\UirEmitter;
use Illuminate\Routing\Router;
use Workbench\App\Http\Controllers\VersionedFormController;

/**
 * A whole older document, with five changes over two directories and two versions undone in it. The other suites read
 * one member at a time, so this is where changes that meet on one shape, and what they leave alone, are held together.
 */
beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 3));
    bindVersionedRequestEngine();

    /** @var Router $router */
    $router = app('router');
    $router->get('api/versioned-forms', [VersionedFormController::class, 'index']);
    $router->post('api/versioned-forms', [VersionedFormController::class, 'store']);
    $router->get('api/versioned-forms/archived', [VersionedFormController::class, 'archived']);
    $router->get('api/versioned-forms/visible', [VersionedFormController::class, 'visible']);
    $router->get('api/versioned-search', [VersionedFormController::class, 'search']);
});

it('publishes an older version with every overlapping change undone', function (): void {
    $document = static fn (string $version): array => [
        'info' => ['title' => 'Forms API', 'version' => $version],
        'routes' => ['include' => ['api/versioned-forms*', 'api/versioned-search']],
        'error_responses' => 'none',
        'api_version' => ['changes' => ['tests/Fixtures/Versioning/Overlapping/Forms', 'tests/Fixtures/Versioning/Overlapping/Archive']],
    ];
    setDocuments([
        'v2026-09-01' => $document('2026-09-01'),
        'v2026-06-01' => $document('2026-06-01'),
        'v2026-03-01' => $document('2026-03-01'),
    ]);

    $result = generateDocument(key: 'v2026-03-01');
    $older = $result->document->toArray();
    $form = $older['components']['schemas']['FormData'];

    // Two changes of one version, chained: undone in class-name order the shape says `name`, and in the order their
    // directories are read it stops at `label` with a warning.
    expect(array_keys($form['properties']))->toContain('name', 'subtotal')->not->toContain('title', 'label')
        ->and($form['required'])->toBe(['id', 'name', 'publishedAt'])
        ->and($older['paths'])->not->toHaveKey('/api/versioned-forms/archived')
        ->and(array_values(array_filter(
            $result->diagnostics,
            static fn (Diagnostic $diagnostic): bool => str_starts_with($diagnostic->code, 'versioning.'),
        )))->toBe([]);

    assertGolden('versioned-overlapping-changes.uir.json', (new UirEmitter)->emit($result->document));
});
