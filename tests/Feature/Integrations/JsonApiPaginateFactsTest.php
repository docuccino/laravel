<?php

declare(strict_types=1);

use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Laravel\Tests\Fixtures\Pagination\PageSizeBoundsController;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Opis\JsonSchema\Validator;

/*
 * The parameters of a `jsonPaginate()` endpoint, written as a bundle and read back: the same document and the
 * same diagnostics, in every mode the package pages in.
 */
beforeEach(function (): void {
    $methods = ['cappedBelowConfig', 'defaultAboveCap', 'withinBounds'];
    $file = (string) (new ReflectionClass(PageSizeBoundsController::class))->getFileName();

    /** @var Router $router */
    $router = app('router');
    $router->setRoutes(new RouteCollection);
    $traces = [];
    foreach ($methods as $method) {
        $router->get('api/zz-page-size/'.$method, [PageSizeBoundsController::class, $method]);
        $traces[PageSizeBoundsController::class.'::'.$method] = TraceScript::forMethod($file, PageSizeBoundsController::class, $method, receiverFqcn: 'Illuminate\\Database\\Eloquent\\Builder');
    }
    app()->instance(TypeEngine::class, WorkbenchEngine::make(traceOverrides: $traces));

    // As the package ships it, which its provider would have merged.
    config()->set('json-api-paginate', require dirname(__DIR__, 5).'/vendor/spatie/laravel-json-api-paginate/config/json-api-paginate.php');
});

it('builds the same document from its pagination facts written down and read back', function (array $config, array $names): void {
    config()->set('json-api-paginate', [...config('json-api-paginate'), ...$config]);
    [$json, $direct] = BundledBuild::collect();
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 5).'/docs/design/multi-language/facts.schema.json'));
    $facts = array_merge(...array_column(json_decode($json, true)['operations'], 'facts'));

    expect(array_column($facts, 'name'))->toBe([...$names, ...$names, ...$names])
        ->and((new Validator)->validate(json_decode($json), $schema)->isValid())->toBeTrue()
        ->and(BundledBuild::from($json))->toBe($direct);
})->with([
    'by number' => [[], ['page[number]', 'page[size]']],
    'by number, with no total' => [['use_simple_pagination' => true], ['page[number]', 'page[size]']],
    'by cursor' => [['use_cursor_pagination' => true], ['page[cursor]', 'page[size]']],
    'under the application\'s own names' => [['pagination_parameter' => 'p', 'number_parameter' => 'n', 'size_parameter' => 's'], ['p[n]', 'p[s]']],
    // The package reads both from one parameter, so each fact says part of what is published for it.
    'under one name for both' => [['number_parameter' => 'size'], ['page[size]', 'page[size]']],
    'in the application\'s own sizes' => [['default_size' => 5, 'max_results' => 7], ['page[number]', 'page[size]']],
]);

it('publishes the golden page sizes from a bundle', function (): void {
    assertGolden('page-size-bounds.uir.json', BundledBuild::from(BundledBuild::collect()[0])[0]);
});

/** Without this the two tests above would pass on a stand-in that ignored what it was given. */
it('builds another document from another bundle', function (Closure $change): void {
    [$json, $direct] = BundledBuild::collect();
    $bundle = json_decode($json);
    $change($bundle->operations[0]);

    expect(BundledBuild::from((string) json_encode($bundle))[0])->not->toBe($direct[0]);
})->with([
    'with no facts' => [fn (stdClass $operation) => $operation->facts = []],
    'with one fact fewer' => [fn (stdClass $operation) => array_shift($operation->facts)],
    'with another default' => [fn (stdClass $operation) => $operation->facts[1]->default = 0],
    'with no default' => [function (stdClass $operation): void {
        unset($operation->facts[1]->default);
    }],
    'with another lower bound' => [fn (stdClass $operation) => $operation->facts[1]->constraints[0]->value = 0],
    'with another upper bound' => [fn (stdClass $operation) => $operation->facts[1]->constraints[1]->value = 0],
    'with no upper bound' => [fn (stdClass $operation) => array_pop($operation->facts[1]->constraints)],
    'with another layer' => [fn (stdClass $operation) => $operation->facts[1]->layer = 'docblock'],
    'with another source' => [fn (stdClass $operation) => $operation->facts[1]->source->line = 1],
]);

/** That the config could not be read is the finder's report rather than a fact, so no bundle carries it. */
it('carries everything but the finder\'s own report of a config it could not read', function (): void {
    config()->set('json-api-paginate', null);
    [$json, [$document, $diagnostics]] = BundledBuild::collect();
    $others = array_values(array_filter($diagnostics, static fn (array $diagnostic): bool => $diagnostic['code'] !== 'json-api-paginate.default-config'));

    expect(count($diagnostics) - count($others))->toBe(3)
        ->and(BundledBuild::from($json))->toBe([$document, $others]);
});
