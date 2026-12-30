<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Tests\Fixtures\WarmNames\NamedBodiesController;
use Docuccino\Laravel\Tests\Fixtures\WarmNames\OtherPostController;
use Docuccino\Laravel\Tests\Fixtures\WarmNames\PostController;
use Docuccino\Laravel\Tests\Fixtures\WarmNames\SharedPostResponse;
use Illuminate\Routing\Router;

/*
 * A body with no identity is named after its content, and its content names other components. What those are called
 * while a build runs turns on which route it met first, so no published name or id may be read off it.
 */
beforeEach(function (): void {
    Docuccino::extend(SharedPostResponse::class);

    /** Three bodies that ask to be `Thing`, two of them alike but for which `Post` they hold; and one that asks to be `Post`. */
    $this->routes = [
        'c' => [PostController::class, 'thing'],
        'e' => [OtherPostController::class, 'thing'],
        'g' => [NamedBodiesController::class, 'anotherThing'],
        'i' => [NamedBodiesController::class, 'named'],
    ];

    /** The name and id of each action's body, and the name of its shared response. */
    $this->build = static function (array $routes): array {
        $document = emittedArray(localityBuild(static function (Router $router) use ($routes): void {
            foreach ($routes as $uri => $action) {
                $router->get('api/'.$uri, $action);
            }
        }));

        $published = [];
        foreach ($routes as $uri => $action) {
            $responses = $document['paths']['/api/'.$uri]['get']['responses'];
            $name = ComponentNames::referenced($responses['200'])[0] ?? null;
            $published[implode('@', $action)] = [$name, $document['components']['schemas'][$name]['x-docuccino']['id'] ?? null, $responses['418']['$ref']];
        }
        ksort($published);

        return $published;
    };
});

afterEach(fn () => removeFragmentCacheDirs('names'));

it('gives bodies that differ names and ids that differ', function (): void {
    $published = ($this->build)($this->routes);

    expect(array_unique(array_column($published, 0)))->toHaveCount(4)
        ->and(array_unique(array_column($published, 1)))->toHaveCount(4)
        ->and(array_unique(array_column($published, 2)))->toHaveCount(2);
});

it('publishes the same names and ids whatever the cache already holds', function (array $stored): void {
    $cold = ($this->build)($this->routes);
    fragmentCacheDir('names');
    foreach ($stored as $uris) {
        ($this->build)(array_intersect_key($this->routes, array_flip($uris)));
    }

    expect(($this->build)($this->routes))->toBe($cold);
})->with([
    'nothing' => [[]],
    'every route' => [[['c', 'e', 'g', 'i']]],
    'the last route' => [[['i']]],
    'every route, each stored alone' => [[['i'], ['g'], ['e'], ['c']]],
]);

it('publishes the same names and ids from workers', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Forking needs the pcntl extension.');
    }

    $cold = ($this->build)($this->routes);
    [$published, $workers] = inWorkers(3, fn (): array => ($this->build)($this->routes));

    expect($workers)->toBeGreaterThan(1)->and($published)->toBe($cold);
});

/** Each uri sorts first, in between or last; the class of `other` and the body of `named` take the slots another route had. */
it('publishes the same names and ids wherever an unrelated route sorts', function (string $action, string $uri): void {
    $routes = $this->routes;
    unset($routes['i']);
    $cold = ($this->build)($routes);
    $beside = [...$routes, $uri => [NamedBodiesController::class, $action]];
    $build = fn (): array => array_intersect_key(($this->build)($beside), $cold);

    $first = $build();
    fragmentCacheDir('names');
    ($this->build)($routes);

    expect($first)->toBe($cold)->and($build())->toBe($cold)->and($build())->toBe($cold);
})->with(['other', 'plain', 'unrelated'])->with(['a', 'd', 'z']);

it('publishes the same names and ids whichever of the bodies sorts first', function (array $uris): void {
    expect(($this->build)(array_combine($uris, $this->routes)))->toBe(($this->build)($this->routes));
})->with([[['i', 'g', 'e', 'c']], [['e', 'c', 'i', 'g']], [['g', 'i', 'c', 'e']]]);
