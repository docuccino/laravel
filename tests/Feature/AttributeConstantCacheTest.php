<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Inference\PhpStan\Metadata\ClassMetadataFactory;
use Docuccino\Laravel\Tests\Support\CountingTypeEngine;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;

/*
 * An attribute that takes its words from a constant of another file: editing that file has to rebuild the route.
 * PHP cannot load a class twice, so what shows it is that the route is built again and not what it then says.
 */

afterEach(fn () => removeFragmentCacheDirs('attribute-constants'));

it('builds a route again when a file its attributes take a constant from is edited', function (string $edited, int $built): void {
    $cached = fragmentCacheDir('attribute-constants');
    $directory = $cached.'-source';
    $namespace = 'Edited'.str_replace('.', '', uniqid('', true));
    mkdir($directory);
    foreach ([
        'Words' => "final class Words { public const TEXT = 'The words of the parameter.'; }",
        'Labels' => "final class Labels { public const TEXT = 'The words of the property.'; }",
        'Unrelated' => "final class Unrelated { public const TEXT = 'Nobody says this.'; }",
        'Data' => 'final class Data { #[\Docuccino\Attributes\Description(Labels::TEXT)] public string $label; }',
        'Controller' => 'final class Controller {
            #[\Docuccino\Attributes\QueryParameter("sort", description: Words::TEXT)]
            #[\Docuccino\Attributes\Response(type: Data::class)]
            public function index() {}
        }',
    ] as $class => $code) {
        file_put_contents($directory.'/'.$class.'.php', "<?php\nnamespace $namespace;\n$code\n");
        require $directory.'/'.$class.'.php';
    }

    try {
        $data = $namespace.'\\Data';
        $engine = new CountingTypeEngine(WorkbenchEngine::make(classOverrides: [$data => (new ClassMetadataFactory)->forClass(new ClassRef($data))]));
        app()->instance(TypeEngine::class, $engine);
        app('router')->get('api/edited', [$namespace.'\\Controller', 'index']);

        $cold = json_encode(generateDocument()->document->toArray());
        $engine->analyzeCount = 0;
        file_put_contents($directory.'/'.$edited.'.php', '// edited', FILE_APPEND);
        $warm = json_encode(generateDocument()->document->toArray());
    } finally {
        array_map(unlink(...), glob($directory.'/*') ?: []);
        rmdir($directory);
    }

    expect($cold)->toContain('The words of the parameter.')->toContain('The words of the property.')
        ->and($warm)->toBe($cold)
        ->and($engine->analyzeCount)->toBe($built);
})->with([
    'on a parameter' => ['Words', 1],
    'on a property' => ['Labels', 1],
    'one nothing takes a word from' => ['Unrelated', 0],
]);
