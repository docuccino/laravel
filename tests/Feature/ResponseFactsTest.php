<?php

declare(strict_types=1);

use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\ExceptionToResponse;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Integrations\InferredHandler\InferredHandlerExceptionToResponse;
use Docuccino\Laravel\Tests\Fixtures\LaravelActions\HtmlResponseAction;
use Docuccino\Laravel\Tests\Fixtures\LaravelActions\PublishArticleAction;
use Docuccino\Laravel\Tests\Fixtures\ResponseFacts\UnreadStatusController;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Router;
use Workbench\App\Data\FormData;
use Workbench\App\Http\Controllers\ExamplesController;
use Workbench\App\Http\Controllers\FormController;

/*
 * What an operation answers, errors included, written as a bundle and read back: the same document and the same
 * diagnostics. The goldens that stand for one producer each are held to a bundle in their own tests.
 */
beforeEach(function (): void {
    bindStubEngine();
    // As the package ships it: where it cannot be read the finder says so, and a bundle does not carry that yet.
    config()->set('json-api-paginate', require dirname(__DIR__, 4).'/vendor/spatie/laravel-json-api-paginate/config/json-api-paginate.php');
});

afterEach(fn () => removeFragmentCacheDirs('response-facts'));

/** The `response` and `error` facts of a bundle, in the order it has them. */
$answers = static fn (string $json): array => array_values(array_filter(
    array_merge(...array_column(json_decode($json, true)['operations'], 'facts')),
    static fn (array $fact): bool => in_array($fact['fact'], ['response', 'error'], true),
));

it('builds the workbench from its facts, cold, warm and in parallel', function () use ($answers): void {
    // Every producer the workbench has a route for, or the last line proves less than it says.
    expect(array_values(array_unique(array_column($answers(BundledBuild::collect()[0]), 'producer'))))->toContain(
        'fallback',
        'inference',
        'attribute',
        'integration:api-resources',
        'integration:framework-errors',
        'integration:implicit-response',
        'integration:inferred-handler',
        'integration:json-api-paginate',
        'integration:query-builder',
        'integration:rate-limit',
    );
    expectSameFromBundle('default', 'response-facts');
});

it('builds what an action answers and refuses from its facts', function () use ($answers): void {
    app('router')->post('api/publish', PublishArticleAction::class);
    app('router')->get('api/page', HtmlResponseAction::class);
    [$json, [$document]] = BundledBuild::collect();
    $paths = json_decode($document, true)['paths'];

    expect($paths['/api/publish']['post']['responses'])->toHaveKey('403')
        ->and($paths['/api/page']['get']['responses']['200']['content'])->toHaveKey('text/html')
        ->and(array_column($answers($json), 'producer'))->toContain('integration:laravel-actions');
    expectSameFromBundle('default', 'response-facts');
});

/** The one error an application shares by itself: the operation says only where it is. */
it('takes a response the application shares from the bundle', function (): void {
    app('router')->get('api/zz-shared/{form}', [FormController::class, 'show']);
    Docuccino::extend(new #[ExtensionOrder(priority: Priorities::FIRST, before: [InferredHandlerExceptionToResponse::class])] class implements ExceptionToResponse
    {
        public function supports(ThrownException $exception, RouteContext $context): bool
        {
            return $context->route->uri === '/api/zz-shared/{form}';
        }

        public function producer(): string
        {
            return 'integration:acme';
        }

        public function toResponse(ThrownException $exception, RouteContext $context, ComponentRegistry $components): ResponseDraft
        {
            $problem = $components->reference('AcmeProblem', ['type' => 'object', 'properties' => ['code' => []]]);
            $shared = $components->referenceResponse('AcmeError', ['description' => 'It failed.', 'content' => ['application/problem+json' => ['schema' => $problem]]]);
            $draft = new ResponseDraft('404');
            $draft->setRef($shared['$ref'], Contribution::integration('acme'));

            return $draft;
        }
    });
    [$json, $direct] = BundledBuild::collect();

    expect(json_decode($direct[0], true)['paths']['/api/zz-shared/{form}']['get']['responses']['404']['$ref'])->toBe('#/components/responses/AcmeError')
        ->and(BundledBuild::compiled($json))->toBe($direct);

    // It is the bundle's word that is published, not the build's own.
    $changed = str_replace('"It failed."', '"It broke."', $json);
    expect(json_decode(BundledBuild::compiled($changed)[0], true)['components']['responses']['AcmeError']['description'])->toBe('It broke.');
});

/** The declared status has no body, so the type inferred for the status nobody read is published nowhere. */
it('carries a body whose type nothing publishes, and publishes neither', function () use ($answers): void {
    $build = static fn (): GenerationResult => localityBuild(
        static fn (Router $router) => $router->delete('api/quiet', [UnreadStatusController::class, 'destroy']),
        static fn (): TypeEngine => WorkbenchEngine::make(analysisOverrides: [
            UnreadStatusController::class.'::destroy' => new ActionAnalysis(returns: [
                new ReturnSite(new ClassT(JsonResponse::class, [new ClassT(FormData::class), ScalarT::int()]), new SourceLocation('')),
            ]),
        ]),
    );
    [$json, $direct] = BundledBuild::collect(build: $build);
    $bodies = array_values(array_filter($answers($json), static fn (array $fact): bool => isset($fact['mediaType'])));
    $type = $bodies[0]['type']['type'] ?? '';

    expect(array_keys(json_decode($direct[0], true)['paths']['/api/quiet']['delete']['responses']))->toBe([204])
        ->and(array_column($bodies, 'status'))->toBe(['default'])
        ->and(json_decode($json, true)['types'])->toHaveKey($type)
        ->and($direct[0])->not->toContain($type)
        ->and(BundledBuild::compiled($json))->toBe($direct);
});

it('takes the examples an author declared of a response from the bundle', function (): void {
    app('router')->get('api/zz-examples/{widget}', [ExamplesController::class, 'show']);
    [$json] = BundledBuild::collect();
    $bundle = json_decode($json);
    $changed = 0;
    foreach ($bundle->operations as $operation) {
        foreach ($operation->facts as $fact) {
            if ($fact->fact === 'response.examples' && $fact->layer === 'attribute' && isset($fact->examples->stocked)) {
                $fact->examples->stocked->summary = 'Said by the bundle.';
                $changed++;
            }
        }
    }

    expect($changed)->toBe(1)
        ->and(BundledBuild::compiled((string) json_encode($bundle, JSON_PRESERVE_ZERO_FRACTION))[0])->toContain('Said by the bundle.');
});

it('publishes no answer a bundle does not state', function (): void {
    [$json, $direct] = BundledBuild::collect();
    $answers = static fn (string $document): array => array_merge(...array_map(
        static fn (array $item): array => array_merge(...array_map(static fn (array $operation): array => array_keys($operation['responses'] ?? []), array_values($item))),
        array_values(json_decode($document, true)['paths']),
    ));

    $bundle = json_decode($json);
    foreach ($bundle->operations as $operation) {
        $operation->facts = array_values(array_filter($operation->facts, static fn (stdClass $fact): bool => $fact->fact !== 'error' && ! str_starts_with($fact->fact, 'response')));
    }

    expect($answers($direct[0]))->not->toBe([])
        ->and($answers(BundledBuild::compiled((string) json_encode($bundle, JSON_PRESERVE_ZERO_FRACTION))[0]))->toBe([]);
});

/** Lower this as the neutral types come to say more. It never rises. */
it('sends a body as a literal only where no neutral type says it', function () use ($answers): void {
    $facts = $answers(BundledBuild::collect()[0]);
    $holders = [...$facts, ...array_merge(...array_column($facts, 'headers'))];
    $literal = array_filter($holders, static fn (array $holder): bool => isset($holder['schema']) || isset($holder['openapi']));

    expect(count($literal))->toBeLessThanOrEqual(1)
        ->and(count(array_filter($holders, static fn (array $holder): bool => isset($holder['type']))))->toBeGreaterThan(50);
});
