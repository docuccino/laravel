<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Tests\Fixtures\DirectWrites\InternalOwnerExtension;
use Docuccino\Laravel\Tests\Fixtures\DirectWrites\SuspendedAccountExtension;
use Docuccino\Laravel\Tests\Fixtures\DirectWrites\TenantHeaderExtension;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\CountingTypeEngine;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Workbench\App\Http\Controllers\FormController;

/*
 * A bundle carries facts. What an application's own extension writes straight onto an operation is in the document
 * and in no fact, so writing a bundle has to say so, and an ordinary build has nothing to say.
 */
beforeEach(function (): void {
    app()->instance(TypeEngine::class, WorkbenchEngine::make());
    config()->set('json-api-paginate', require dirname(__DIR__, 4).'/vendor/spatie/laravel-json-api-paginate/config/json-api-paginate.php');
});

afterEach(fn () => removeFragmentCacheDirs('direct-writes'));

dataset('application extensions', [[static function (): void {
    Docuccino::extend(TenantHeaderExtension::class);
    Docuccino::extend(SuspendedAccountExtension::class);
    Docuccino::extend(InternalOwnerExtension::class);
}]]);

$reported = static function (GenerationResult $result): array {
    $messages = [];
    foreach ($result->diagnostics as $diagnostic) {
        if ($diagnostic instanceof Diagnostic && $diagnostic->code === 'facts.direct-write') {
            $messages[$diagnostic->routeSignature][] = $diagnostic->message;
        }
    }
    ksort($messages);

    return $messages;
};

$says = static fn (string $parts): array => ["An extension wrote to this operation directly, so the facts bundle does not have these parts as the document does: {$parts}."];

it('names each operation written to directly, and what the bundle lacks', function (Closure $extend) use ($reported, $says): void {
    [, $without] = BundledBuild::types(static fn (): GenerationResult => generateDocument());
    $before = $reported($without);
    $extend();
    [, $with] = BundledBuild::types(static fn (): GenerationResult => generateDocument());

    $added = array_filter($reported($with), static fn (array $messages, string $route): bool => $messages !== ($before[$route] ?? null), ARRAY_FILTER_USE_BOTH);
    expect($added)->toBe([
        'GET /api/forms' => $says('x-internal-owner, header parameter X-Tenant, response 200, response 403'),
        'GET /api/forms/{form}' => $says('header parameter X-Tenant'),
    ]);
})->with('application extensions');

it('says the same out of the cache, and in the bundle itself', function (Closure $extend) use ($reported): void {
    $extend();
    $engine = new CountingTypeEngine(WorkbenchEngine::make());
    app()->instance(TypeEngine::class, $engine);
    fragmentCacheDir('direct-writes');
    $build = static fn (): GenerationResult => BundledBuild::types(static fn (): GenerationResult => generateDocument())[1];
    $cold = $reported($build());
    $analysed = $engine->analyzeCount;

    expect($cold)->toHaveKey('GET /api/forms')
        ->and($reported($build()))->toBe($cold)
        ->and($engine->analyzeCount)->toBe($analysed);

    $bundle = json_decode(BundledBuild::collect()[0], true);
    $sent = array_column(array_filter($bundle['diagnostics'], static fn (array $diagnostic): bool => $diagnostic['code'] === 'facts.direct-write'), 'message');
    expect($sent)->toEqualCanonicalizing(array_merge(...array_values($cold)));
})->with('application extensions');

it('says nothing of the server a route on its own host is given, which a bundle has', function () use ($reported): void {
    app('router')->domain('{tenant}.example.com')->get('api/zz-hosted', [FormController::class, 'index'])->whereIn('tenant', ['acme', 'globex']);
    [, $result] = BundledBuild::types(static fn (): GenerationResult => generateDocument());
    $sent = array_column(json_decode(BundledBuild::collect()[0], true)['operations'], 'facts', 'path')['/api/zz-hosted'];

    expect($result->document->toArray()['paths']['/api/zz-hosted']['get'])->toHaveKey('servers')
        ->and(array_values(array_filter(array_column($sent, 'servers'))))->toBe([$result->document->toArray()['paths']['/api/zz-hosted']['get']['servers']])
        ->and($reported($result))->not->toHaveKey('GET {tenant}.example.com/api/zz-hosted');
});

it('says nothing in a build that writes no bundle', function (Closure $extend) use ($reported): void {
    $extend();
    // Not even after one that did, in the same cache.
    fragmentCacheDir('direct-writes');
    BundledBuild::types(static fn (): GenerationResult => generateDocument());
    $result = generateDocument();
    expect(json_encode($result->document->toArray()))->toContain('X-Tenant')->and($reported($result))->toBe([]);
})->with('application extensions');
