<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Pipeline\BuildWorkers;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Facts\FactsWriter;
use Docuccino\Laravel\Facts\TypeFacts;
use Docuccino\Laravel\Tests\Fixtures\ComponentNames\ClaimController;
use Docuccino\Laravel\Tests\Fixtures\ComponentNames\SsoController;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\LocalityEngine;
use Docuccino\Laravel\Tests\Support\WrittenBundle;
use Illuminate\Routing\Router;
use PHPUnit\Framework\ExpectationFailedException;

/*
 * The types of a build written in its bundle. Each golden whose components are of a kind of their own is also
 * built from its bundle, beside the test that holds it; here is what a bundle owes whatever it holds.
 */

afterEach(fn () => removeFragmentCacheDirs('bundled-types'));

it('publishes the workbench document from the types of a bundle', function (): void {
    bindStubEngine();
    // As the package ships it: where it cannot be read the finder says so, and a bundle does not carry that yet.
    config()->set('json-api-paginate', require dirname(__DIR__, 4).'/vendor/spatie/laravel-json-api-paginate/config/json-api-paginate.php');

    BundledBuild::expectGolden('workbench.uir.json', generateDocument(...));
});

/** Lower this as a kind of type gets facts of its own. */
it('still writes every type as a literal', function (): void {
    bindStubEngine();
    [$types] = BundledBuild::types(generateDocument(...));

    expect(count(array_filter($types, static fn (array $type): bool => isset($type['schema']))))->toBeLessThanOrEqual(20)->toBeGreaterThan(0);
});

it('writes the same types whatever built them, and whatever order they were met in', function (): void {
    $routes = static fn (bool $reversed): Closure => static function (Router $router) use ($reversed): void {
        $all = [
            ['post', 'api/zz-sso-a', [SsoController::class, 'store']],
            ['get', 'api/zz-sso-b', [SsoController::class, 'show']],
            ['get', 'api/zz-api-user', [ClaimController::class, 'apiUser']],
            ['get', 'api/zz-admin-user', [ClaimController::class, 'adminUser']],
            // Meets a shape of the routes above before any of them does.
            ...($reversed ? [['get', 'api/aaa', [SsoController::class, 'show']]] : [['get', 'api/zzz', [SsoController::class, 'show']]]),
        ];
        foreach ($reversed ? array_reverse($all) : $all as [$method, $uri, $action]) {
            $router->{$method}($uri, $action);
        }
    };
    $types = static fn (bool $reversed = false): string => FactsWriter::write([], BundledBuild::types(static fn (): GenerationResult => localityBuild($routes($reversed), LocalityEngine::factory()))[0]);

    $cold = $types();
    expect(json_decode($cold, true)['types'])->toHaveKeys(['AuthenticationSSOConnectionData', 'SSOSSOConnectionData']);

    $dir = fragmentCacheDir('bundled-types');
    expect($types())->toBe($cold)
        ->and(glob($dir.'/*.json'))->not->toBe([])
        ->and($types())->toBe($cold)
        // Warm for all but one route, and the slots of the others move with it.
        ->and($types(reversed: true))->toBe($cold);

    if (BuildWorkers::forkable()) {
        fragmentCacheDir('bundled-types');
        app()->instance(BuildWorkers::class, new BuildWorkers(static fn (): int => 3));
        expect($types())->toBe($cold);
    }
});

/** An anonymous class is named by its path, which is another on every machine. */
it('leaves out a type named after a file of this machine, and says so', function (): void {
    $components = new ComponentRegistry;
    $components->registerSchema('Value', ['type' => 'object'], (new class {})::class);
    $components->registerSchema('Order', ['properties' => ['value' => ['$ref' => '#/components/schemas/Value']]], 'App\Order');
    $problems = new ValueReader;

    $json = FactsWriter::write([], TypeFacts::of($components, $problems));

    expect($json)->not->toContain(basename(__FILE__))
        ->and($problems->problems())->toBe(['types.Value.identity is not text of 1 to 512 characters, none of them a control character.'])
        ->and(FactsBundle::read($json)->problems())->toBe(['types.Order.schema leads to `#/components/schemas/Value`, which is no type that was read, so the type accepts anything.']);
});

it('splits an identity into the type and which of its shapes this is', function (string $id, string $asked, array $stated): void {
    $components = new ComponentRegistry;
    $components->registerSchema($asked, ['type' => 'object'], $id);

    $type = array_values(TypeFacts::of($components))[0];
    unset($type['schema']);

    expect($type)->toBe($stated);
})->with([
    'a class' => ['App\Data\Post', 'Post', ['identity' => 'App\Data\Post', 'name' => 'Post', 'namespace' => ['App', 'Data']]],
    'a class given a name' => ['App\Data\Post', 'Article', ['identity' => 'App\Data\Post', 'name' => 'Post', 'namespace' => ['App', 'Data'], 'component' => 'Article']],
    'a request shape' => ['App\Data\Post#request', 'Post', ['identity' => 'App\Data\Post', 'name' => 'Post', 'namespace' => ['App', 'Data'], 'view' => 'request']],
    'a part of one' => ['App\Data\Post#request/kind=a', 'PostRequestA', ['identity' => 'App\Data\Post', 'name' => 'Post', 'namespace' => ['App', 'Data'], 'view' => 'request/kind=a', 'component' => 'PostRequestA']],
    'a pinned identity' => ['post.v1', 'Post', ['identity' => 'post.v1', 'name' => 'Post', 'namespace' => []]],
    'segments PHP did not capitalise' => ['app\my_models\Post', 'Post', ['identity' => 'app\my_models\Post', 'name' => 'Post', 'namespace' => ['app', 'my_models']]],
]);

it('notices an object sent as a list', function (string $schema): void {
    $json = '{"facts":"0.1","adapter":{"name":"a","version":"1","language":"php","framework":"b"},"packages":{},"types":{"a":{"name":"A","schema":'.$schema.'}},"operations":[]}';

    expect(fn () => WrittenBundle::checked($json))->toThrow(ExpectationFailedException::class, 'types.a.schema is not JSON Schema');
})->with(['{"properties":[{"type":"string"}]}', '{"items":{"not":[]}}', '{"discriminator":{"propertyName":"a","mapping":["b"]}}']);
