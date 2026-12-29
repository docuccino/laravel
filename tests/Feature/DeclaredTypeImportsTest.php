<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Inference\PhpStan\Metadata\ClassMetadataFactory;
use Docuccino\Laravel\Tests\Fixtures\AdoptedUnion\AnswerRequest;
use Docuccino\Laravel\Tests\Fixtures\AdoptedUnion\CountAnswer;
use Docuccino\Laravel\Tests\Fixtures\AdoptedUnion\LettersAnswer;
use Docuccino\Laravel\Tests\Fixtures\AdoptedUnion\MeasureAnswer;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\DeclaringController;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\NamingController;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\PlainController;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\ReplyController;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\ReplyData;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\ReplyRequest;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Shared\Brushes;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Shared\PaletteController;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\StatingController;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Texture;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;

/*
 * A class name in a `type:` string means what it means in the file it is written in, whichever attribute holds the
 * string. That is PHP's own rule for a name and the only one an author can check by looking, so a base controller, a
 * trait and a request class each answer for the names they write, and none of them for a neighbour's.
 */

/** Every place a declared type can land, each read off one operation. */
$sites = static function (array $operation): array {
    $schemas = array_column($operation['parameters'], 'schema', 'in');
    $schemas['body'] = $operation['requestBody']['content']['application/json']['schema']['properties']['body'];
    $schemas['response'] = $operation['responses']['200']['content']['application/json']['schema'];
    $schemas['response header'] = $operation['responses']['200']['headers']['X-Sent']['schema'];

    return array_map(static function (array $schema): array {
        unset($schema['x-docuccino']);

        return $schema;
    }, $schemas);
};

/** @param array<string, mixed> $schema */
$everywhere = static fn (array $schema): array => array_fill_keys(['path', 'query', 'header', 'cookie', 'body', 'response', 'response header'], $schema);

$operation = static function (string $controller, string $action): array {
    bindStubEngine();
    app('router')->post('api/{path}', [$controller, $action]);

    return generateDocument()->document->toArray()['paths']['/api/{path}']['post'];
};

it('reads a name as its file would, at every attribute that takes a type', function (string $action, array $schema) use ($sites, $everywhere, $operation): void {
    expect($sites($operation(NamingController::class, $action)))->toEqual($everywhere($schema));
})->with([
    'an imported enum' => ['imported', ['$ref' => '#/components/schemas/Tone']],
    'an imported class' => ['importedClass', ['$ref' => '#/components/schemas/WidgetData']],
    'an alias' => ['aliased', ['$ref' => '#/components/schemas/Finish']],
    'a class of the same namespace' => ['neighbour', ['$ref' => '#/components/schemas/Texture']],
    'a name inside a type' => ['listed', ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Tone']]],
    'a full name' => ['qualified', ['$ref' => '#/components/schemas/Tone']],
    'a full name with its leading slash' => ['rooted', ['$ref' => '#/components/schemas/Tone']],
    // `::class` writes a full name with no slash, so this is one an author wrote correctly.
    'a class constant that starts like an import' => ['underAnImport', ['type' => 'string', 'format' => 'date-time']],
    // Nothing is known of it, so nothing is claimed: an object, not a guess at which class was meant.
    'a name nothing answers to' => ['unresolvable', ['type' => 'object']],
]);

it('takes no class for a name in another case, whatever is loaded and whatever disk it is on', function (string $action) use ($sites, $everywhere, $operation): void {
    // PHP finds a loaded class under any case, which is what a case-insensitive disk does for one not loaded yet.
    expect(enum_exists(Texture::class))->toBeTrue()->and(enum_exists(Tone::class))->toBeTrue();

    expect($sites($operation(NamingController::class, $action)))->toEqual($everywhere(['type' => 'object']));
})->with(['a neighbour' => 'miscasedNeighbour', 'an import' => 'miscasedImport', 'a full name' => 'miscasedFull']);

it('reads a name in the file that wrote it, not the file of the action it lands on', function (string $controller, string $action, string $component) use ($sites, $everywhere, $operation): void {
    expect($sites($operation($controller, $action)))->toEqual($everywhere(['$ref' => '#/components/schemas/'.$component]));
})->with([
    'a base controller\'s, on a child\'s action' => [PlainController::class, 'own', 'Tone'],
    'a base controller\'s, on its own action' => [PlainController::class, 'inherited', 'Tone'],
    'an action\'s own' => [StatingController::class, 'stated', 'Finish'],
    'a trait\'s, on the action it brings' => [StatingController::class, 'brushed', 'Texture'],
    'a child controller\'s, on an inherited action' => [DeclaringController::class, 'inherited', 'Finish'],
]);

it('keeps the fragment on the file each name was read in', function (string $controller, string $action, string $written, string $enum): void {
    $dir = fragmentCacheDir('declared-imports');

    try {
        bindStubEngine();
        app('router')->post('api/{path}', [$controller, $action]);
        generateDocument();

        $files = [];
        foreach (glob($dir.'/*.json') ?: [] as $fragment) {
            $files = [...$files, ...array_column(json_decode((string) file_get_contents($fragment), true)['dependencies'], 'file')];
        }

        // The enum's cases are copied into the document, so its file is one the fragment rests on too.
        expect($files)->toContain((string) (new ReflectionClass($written))->getFileName())
            ->and($files)->toContain((string) (new ReflectionClass($enum))->getFileName());
    } finally {
        removeFragmentCacheDir($dir);
    }
})->with([
    'a base controller' => [PlainController::class, 'own', PaletteController::class, Tone::class],
    'a trait' => [StatingController::class, 'brushed', Brushes::class, Texture::class],
]);

/** The request side, with the rules and the class shapes read from the fixtures themselves. */
$engine = static function (): TypeEngine {
    $factory = new ClassMetadataFactory;
    $classes = [];
    foreach ([CountAnswer::class, MeasureAnswer::class, LettersAnswer::class, ReplyData::class] as $class) {
        $classes[$class] = $factory->forClass(new ClassRef($class));
    }
    $rules = TraceScript::forMethod((string) (new ReflectionClass(AnswerRequest::class))->getFileName(), AnswerRequest::class, 'rules');

    return WorkbenchEngine::make(classOverrides: $classes, traceOverrides: [
        AnswerRequest::class.'::rules' => $rules,
        ReplyRequest::class.'::rules' => $rules,
    ]);
};

$replies = static function (Router $router): void {
    foreach (['request', 'data', 'action', 'both'] as $action) {
        $router->post('api/replies/'.$action, [ReplyController::class, $action]);
    }
};

it('reads a request type\'s own declaration in the file of that type', function () use ($engine, $replies): void {
    $document = localityBuild($replies, $engine)->document->toArray();
    $schemas = $document['components']['schemas'];
    $body = static fn (string $action): array => $document['paths']['/api/replies/'.$action]['post']['requestBody']['content']['application/json']['schema'];

    expect($schemas['ReplyRequest']['properties']['tone'])->toBe(['$ref' => '#/components/schemas/Tone'])
        ->and($schemas['ReplyDataRequest']['properties']['tone'])->toBe(['$ref' => '#/components/schemas/Tone'])
        // One operation, two files that each mean something else by the one name.
        ->and($body('both')['properties']['tone'])->toBe(['$ref' => '#/components/schemas/Tone'])
        ->and($body('both')['properties']['finish'])->toBe(['$ref' => '#/components/schemas/Finish']);

    // Whether a declaration adopts the union the rules split is asked before it is written, so that question has to
    // read the name the way the writing does.
    foreach ([$schemas['ReplyRequest'], $body('action')] as $schema) {
        expect($schema['properties']['answer']['anyOf'][0]['discriminator']['mapping'] ?? null)->toBe([
            'count' => '#/components/schemas/CountAnswer',
            'letters' => '#/components/schemas/LettersAnswer',
            'measure' => '#/components/schemas/MeasureAnswer',
        ]);
    }
});

it('builds warm what it builds cold', function () use ($engine, $replies): void {
    $all = static function (Router $router) use ($replies): void {
        $replies($router);
        $router->post('api/own/{path}', [PlainController::class, 'own']);
        $router->post('api/stated/{path}', [StatingController::class, 'stated']);
        $router->post('api/brushed/{path}', [StatingController::class, 'brushed']);
        $router->post('api/declaring/{path}', [DeclaringController::class, 'inherited']);
        $router->post('api/unresolvable/{path}', [NamingController::class, 'unresolvable']);
    };

    assertWarmEqualsCold($replies, $all, $engine);
    assertWarmEqualsCold($all, $all, $engine);
});
