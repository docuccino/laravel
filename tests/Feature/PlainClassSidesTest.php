<?php

declare(strict_types=1);

use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Inference\PhpStan\Metadata\ClassMetadataFactory;
use Docuccino\Laravel\Tests\Fixtures\PlainSides\Reply;
use Docuccino\Laravel\Tests\Fixtures\PlainSides\ReplyController;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;

/*
 * One plain class with everything that decides its schema at once: it holds itself, a default makes it two shapes,
 * a docblock and an attribute contest one property, and it carries declarations nobody can honour. Each has a test
 * of its own; what is held here is that they do not disturb one another, in the document or in what is reported.
 *
 * Class metadata is the engine's own reflection of the fixture; the route's return type is scripted.
 */
$engine = static fn (): TypeEngine => WorkbenchEngine::make(
    classOverrides: [Reply::class => (new ClassMetadataFactory)->forClass(new ClassRef(Reply::class))],
    analysisOverrides: [
        ReplyController::class.'::show' => new ActionAnalysis(returns: [new ReturnSite(new ClassT(Reply::class), new SourceLocation(''))]),
    ],
);

$store = static fn (Router $router) => $router->post('api/zz-replies', [ReplyController::class, 'store']);
$show = static fn (Router $router) => $router->get('api/zz-replies/show', [ReplyController::class, 'show']);
$both = static function (Router $router) use ($store, $show): void {
    $store($router);
    $show($router);
};

it('publishes each side of a plain class that holds itself, beside what it could not read', function () use ($engine, $both): void {
    $result = localityBuild($both, $engine);

    assertGolden('plain-class-sides.uir.json', (new UirEmitter)->emit($result->document));

    $schemas = emittedArray($result)['components']['schemas'];

    // A client may leave out what the default fills in; a response always writes it. Each side holds its own.
    expect($schemas['Reply']['required'])->toContain('likes')
        ->and($schemas['ReplyRequest']['required'])->not->toContain('likes')
        ->and(json_encode($schemas['Reply']['properties']['answers'], JSON_UNESCAPED_SLASHES))->toContain('"#/components/schemas/Reply"')
        ->and(json_encode($schemas['ReplyRequest']['properties']['answers'], JSON_UNESCAPED_SLASHES))->toContain('"#/components/schemas/ReplyRequest"');

    foreach ([$schemas['Reply'], $schemas['ReplyRequest']] as $schema) {
        expect($schema['properties'])->toHaveKeys(['text', 'answers', 'author', 'likes'])->not->toHaveKey('address')
            // The attribute outranks the docblock on the property they contest, and one PHP cannot build outranks nothing.
            ->and($schema['properties']['text']['description'])->toBe('What was said.')
            ->and($schema['properties']['text']['example'])->toBe('from-the-attribute')
            ->and($schema['properties']['text']['x-docuccino']['mock'])->toBe(['faker' => 'sentence'])
            ->and($schema['properties']['author']['description'])->toBe('Who said it.')
            ->and($schema['properties']['likes'])->not->toHaveKey('example');
    }

    // Everything the class says that cannot be honoured. A build sorts these; ClassTypeToSchemaTest has the order made.
    $about = array_values(array_filter($result->diagnostics, static fn ($diagnostic): bool => str_contains($diagnostic->message, Reply::class)));
    expect(array_values(array_unique(array_column($about, 'code'))))->toEqualCanonicalizing([
        'attribute.hidden-unmatched',
        'docblock.example-untypable',
        'attribute.unreadable',
        'attribute.mock-unknown-property',
    ]);
});

it('publishes the same class whichever side is met first, and warm as cold', function () use ($engine, $store, $show, $both): void {
    $first = emittedArray(localityBuild($both, $engine));
    $second = emittedArray(localityBuild(static function (Router $router) use ($store, $show): void {
        $show($router);
        $store($router);
    }, $engine));

    expect($second['components'])->toBe($first['components'])
        ->and($second['paths'])->toBe($first['paths']);

    assertWarmEqualsCold($both, $both, $engine);
});
