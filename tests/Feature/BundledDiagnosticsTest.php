<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Provenance\MessagePaths;
use Docuccino\Core\Provenance\Source;
use Docuccino\Laravel\Facts\FactsWriter;
use Docuccino\Laravel\Tests\Support\BundledBuild;

/*
 * What a build reports travels in its bundle, of the application and of docuccino.yaml alike, so that the document
 * made of the bundle alone reports the same.
 */

it('reports from a bundle what the build reported', function (): void {
    bindStubEngine();
    app('router')->get('api/nothing-there', ['Missing\\Controller', 'show']);
    // A setting of the wrong type, which is the project's mistake and no route's.
    setBuild('documents.default.routes.include_vendor', 'perhaps');
    [$json, $direct] = BundledBuild::collect();
    $bundle = json_decode($json);

    expect(array_column($bundle->diagnostics, 'code'))->toContain('route.build-failed')
        ->and(array_column($direct[1], 'code'))->toContain('config.not-a-switch')
        ->and(array_column($bundle->diagnostics, 'code'))->toContain('config.not-a-switch')
        ->and(BundledBuild::compiled($json))->toBe($direct);

    unset($bundle->diagnostics);
    expect(array_column(BundledBuild::compiled((string) json_encode($bundle, JSON_PRESERVE_ZERO_FRACTION))[1], 'code'))->not->toContain('route.build-failed');
});

it('sends no path of this machine', function (): void {
    $problems = new ValueReader;
    $sent = FactsWriter::diagnostics([new Diagnostic(
        Severity::Error,
        'route.build-failed',
        'It failed in '.base_path('app/Http/A.php').':3 of GET /api/users/{user}.',
        new Source(base_path('app/Http/A.php'), 3),
        'GET /api/users/{user}',
        "Look at it.\nIt is ".base_path('app/Http/A.php').'.',
    )], app(MessagePaths::class), $problems);

    expect($sent)->toBe([[
        'severity' => 'error',
        'code' => 'route.build-failed',
        'message' => 'It failed in app/Http/A.php:3 of GET /api/users/{user}.',
        'routeSignature' => 'GET /api/users/{user}',
        'help' => "Look at it.\nIt is app/Http/A.php.",
    ]])->and($problems->problems())->toBe(['diagnostics[0].source.file is not a path inside the project.']);
});
