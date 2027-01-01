<?php

declare(strict_types=1);

use Docuccino\Core\Document\Operation;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Core\Provenance\MessagePaths;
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
 * The types of a build written in its bundle. Every golden is held to what core makes of its bundle
 * ({@see BundledBuild}); here is what a bundle owes whatever it holds.
 */

afterEach(fn () => removeFragmentCacheDirs('bundled-types'));

/** It may only fall. Three have a field with an example, and one a column that is a list or an object. */
it('writes few types as a literal', function (): void {
    bindStubEngine();
    $types = json_decode(BundledBuild::collect()[0], true)['types'];
    $literals = array_filter($types, static fn (array $type): bool => isset($type['schema']));

    expect(count($types))->toBeGreaterThanOrEqual(20)
        ->and(count($literals))->toBeLessThanOrEqual(4);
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
    $types = static fn (bool $reversed = false): string => (string) json_encode(json_decode(BundledBuild::collect(build: static fn (): GenerationResult => localityBuild($routes($reversed), LocalityEngine::factory()))[0])->types);

    $cold = $types();
    expect(json_decode($cold, true))->toHaveKeys(['AuthenticationSSOConnectionData', 'SSOSSOConnectionData']);

    $dir = fragmentCacheDir('bundled-types');
    expect($types())->toBe($cold)
        ->and(glob($dir.'/*.json'))->not->toBe([])
        ->and($types())->toBe($cold)
        // Warm for all but one route, and the slots of the others move with it.
        ->and($types(reversed: true))->toBe($cold);

    expectSameInWorkers('bundled-types', $types, $cold);
});

/** An anonymous class is named by its path, which is another on every machine. */
it('leaves out a type named after a file of this machine, and says so', function (): void {
    $components = new ComponentRegistry;
    $components->registerSchema('Value', ['type' => 'object'], (new class {})::class);
    $components->registerSchema('Order', ['properties' => ['value' => ['$ref' => '#/components/schemas/Value']]], 'App\Order');
    $problems = new ValueReader;

    $json = FactsWriter::write([new OperationFragment('/orders', 'get', new Operation, 'GET /orders', componentSchemas: $components->schemas(), facts: [], handler: 'App\Orders')], $components, new DocumentConfig('default', []), app(MessagePaths::class), problems: $problems);

    expect($json)->not->toContain(basename(__FILE__))
        ->and($problems->problems())->toBe(['types.Value.identity is not text of 1 to 512 characters, none of them a control character.'])
        ->and(FactsBundle::read($json)->problems())->toBe(['types.Order leads to `#/components/schemas/Value`, which is no type that was read, so the type accepts anything.']);
});

it('splits an identity into the type and which of its shapes this is', function (string $id, string $asked, array $stated): void {
    $components = new ComponentRegistry;
    $components->registerSchema($asked, ['type' => 'object'], $id);

    $type = array_values(TypeFacts::of($components))[0];
    unset($type['fields']);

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
