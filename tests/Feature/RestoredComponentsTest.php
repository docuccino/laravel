<?php

declare(strict_types=1);

use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Tests\Fixtures\WarmNames\OtherPostController;
use Docuccino\Laravel\Tests\Fixtures\WarmNames\PostController;
use Docuccino\Laravel\Tests\Fixtures\WarmNames\SharedPostResponse;
use Illuminate\Routing\Router;

/*
 * Two controllers answer with a class called `Post` each, in a body and a shared response that are the same bytes
 * wherever only one of the two was built. Stored that way, they still have to come back as what each route answers.
 */
beforeEach(function (): void {
    Docuccino::extend(SharedPostResponse::class);
    $this->both = ['a' => PostController::class, 'b' => OtherPostController::class];

    /** The values of the `Post` each route's body and shared response lead to. */
    $this->build = static function (array $routes): array {
        $document = emittedArray(localityBuild(static function (Router $router) use ($routes): void {
            foreach ($routes as $uri => $controller) {
                $router->get('api/'.$uri, [$controller, 'thing']);
            }
        }));
        $values = static function (mixed $node) use (&$values, $document): array {
            if (! is_array($node)) {
                return [];
            }
            if (isset($node['$ref'])) {
                [, , $kind, $name] = explode('/', $node['$ref']);

                return $values($document['components'][$kind][$name]);
            }

            return array_merge($node['enum'] ?? (isset($node['const']) ? [$node['const']] : []), ...array_values(array_map($values, array_diff_key($node, ['x-docuccino' => true]))));
        };

        return array_map(
            static fn (string $uri): array => array_map($values, array_intersect_key($document['paths']['/api/'.$uri]['get']['responses'], [200 => true, 418 => true])),
            array_combine(array_keys($routes), array_keys($routes)),
        );
    };
    $this->said = ['a' => [200 => ['draft'], 418 => ['draft']], 'b' => [200 => ['letter'], 418 => ['letter']]];
});

afterEach(fn () => removeFragmentCacheDirs('restored'));

it('answers with the class each route names in a direct build', function (): void {
    expect(($this->build)($this->both))->toBe($this->said);
});

it('answers with the class each route names when one of them comes from the cache', function (string $stored): void {
    fragmentCacheDir('restored');
    ($this->build)([$stored => $this->both[$stored]]);

    expect(($this->build)($this->both))->toBe($this->said);
})->with(['a', 'b']);

it('answers with the class each route names when both were stored alone', function (): void {
    fragmentCacheDir('restored');
    ($this->build)(['a' => PostController::class]);
    ($this->build)(['b' => OtherPostController::class]);

    expect(($this->build)($this->both))->toBe($this->said);
});

it('answers with the class each route names when workers built them', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Forking needs the pcntl extension.');
    }

    // One controller is one unit of work and starts no builder, so it counts whatever else the build forks.
    [, $others] = inWorkers(2, fn (): array => ($this->build)(['a' => PostController::class]));
    [$answers, $workers] = inWorkers(2, fn (): array => ($this->build)($this->both));

    expect($workers - $others)->toBe(2)->and($answers)->toBe($this->said);
});
