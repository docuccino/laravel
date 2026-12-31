<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Laravel\Tests\Fixtures\ApiResources\ReleaseResource;
use Docuccino\Laravel\Tests\Fixtures\Eloquent\Widget;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;

/**
 * The statuses a resource or model an action returns is documented under. Laravel answers 201 where the
 * model's `wasRecentlyCreated` is set and 200 where it is not, so a document naming only one of them where
 * both can happen refuses an answer the server sends. The types are stubbed; `RealEngineIntegrationsTest`
 * reads the same forms with the real engine.
 *
 * In a body, `W` is a model, `R` a resource, `$m` holds a `W` and `$q` a query of them.
 *
 * @param  list<DType>|null  $returns  what the action returns, one resource where null
 * @return array<array-key, array<string, mixed>>
 */
function createdStatuses(string $body, string $verb = 'post', ?array $returns = null, string $parameters = '', string $path = 'api/zz-created'): array
{
    // What an application is left with once a package it extended is gone.
    static $unloadable = null;
    $unloadable ??= spl_autoload_register(static fn (string $name) => $name === 'UnloadableModel' ? eval('class UnloadableModel implements MissingContract {}') : null);

    $class = 'Stores'.substr(sha1($body.$path), 0, 12);
    $file = sys_get_temp_dir()."/docuccino-{$class}-".getmypid().'.php';
    file_put_contents($file, "<?php\nuse ".Widget::class.' as W; use '.ReleaseResource::class." as R;\nfinal class {$class} { public function act({$parameters}) { {$body} } }");
    if (! class_exists($class, false)) {
        require $file;
    }

    try {
        $widget = new ClassT(Widget::class);
        $engine = static fn (): TypeEngine => WorkbenchEngine::make(
            analysisOverrides: [
                $class.'::act' => new ActionAnalysis(returns: array_map(static fn (DType $type): ReturnSite => new ReturnSite($type, new SourceLocation('')), $returns ?? [new ClassT(ReleaseResource::class)])),
            ],
            traceOverrides: [$class.'::act' => TraceScript::forMethod(
                (string) realpath($file),
                $class,
                'act',
                ['m' => $widget, 'q' => new ClassT('Illuminate\\Database\\Eloquent\\Builder')],
                'Illuminate\\Database\\Eloquent\\Model',
                array_fill_keys(['create', 'first', 'firstOr', 'firstOrNew', 'firstOrCreate', 'updateOrCreate', 'load', 'fresh', 'fill', 'made'], $widget),
            )],
        );
        $result = localityBuild(static fn (Router $router) => $router->{$verb}($path, [$class, 'act']), $engine);
    } finally {
        unlink($file);
    }
    $responses = emittedArray($result)['paths']['/'.$path][$verb]['responses'];

    return array_filter($responses, static fn (int|string $status): bool => (int) $status < 300, ARRAY_FILTER_USE_KEY);
}

it('documents 201 alone for a model that is certainly just stored', function (string $body): void {
    expect(array_keys(createdStatuses($body)))->toBe([201]);
})->with([
    'in place' => 'return new R(W::create([]));',
    'through make()' => 'return R::make(W::create([]));',
    'by a query' => 'return new R($q->create([]));',
    'in a variable' => '$m = W::create([]); return new R($m);',
    'with a relation loaded' => '$m = W::create([]); return new R($m->load("x"));',
    'saved' => '$m = new W; $m->save(); return new R($m);',
    'filled and saved' => '$m = new W; $m->fill([])->save(); return new R($m);',
    'inside the block that returns it' => 'if (1) { $m = W::create([]); return new R($m); } throw new \\Exception;',
    'handed on by value' => '$m = W::create([]); event(new \\ArrayObject([$m])); event($m); \\Illuminate\\Support\\Facades\\Event::dispatch($m); return new R($m);',
    'dressed' => 'return (new R(W::create([])))->additional([])->response()->header("a", "b");',
    'sent by hand' => 'return (new R(W::create([])))->toResponse($a);',
    'every arm' => 'return $a ? new R(W::create([])) : R::make($q->create([]));',
    'or refused' => 'return $a ? new R(W::create([])) : throw new \\Exception;',
    'stored before a condition' => '$m = W::create([]); if (1) { return new R($m); } return new R($m->load("x"));',
]);

it('documents 200 alone where nothing of that class is stored', function (string $body): void {
    expect(array_keys(createdStatuses($body)))->toBe([200]);
})->with([
    'found' => 'return new R(W::first());',
    'found and saved' => '$m = W::first(); $m->fill([])->save(); return new R($m);',
    'made and not stored' => 'return new R(new W);',
    'around nothing' => 'return new R(null);',
    'another class stored beside it' => '\\Workbench\\App\\Models\\Form::create([]); $m = W::first(); return new R($m);',
    'aborted where a query finds none' => 'return new R($q->firstOr(fn () => throw new \\Exception));',
]);

/** 201 alone would refuse a 200 the server sends, and 200 alone a 201. */
it('documents both where a model of that class is stored any other way', function (string $body): void {
    expect(array_keys(createdStatuses($body)))->toBe([200, 201]);
})->with([
    'the database decides' => 'return new R(W::updateOrCreate([]));',
    'the same in a variable' => '$m = $q->firstOrCreate([]); return new R($m);',
    'the same in two steps' => '$m = W::firstOrNew([]); $m->save(); return new R($m);',
    'saved by one path' => '$m = new W; if (! $preview) $m->save(); return new R($m);',
    'saved in the other branch' => '$m = new W; if (1) { $m->save(); } else { return new R($m); } return new R($m);',
    'saved behind an operator' => '$m = new W; $a && $m->save(); return new R($m);',
    'saved after it is returned' => '$m = new W; if (1) { return new R($m); } $m->save(); return new R($m);',
    'saved in a loop' => '$m = new W; foreach ($a as $b) { $m->save(); } return new R($m);',
    'saved in a case' => '$m = new W; switch ($a) { case 1: $m->save(); break; } return new R($m);',
    'saved if nothing fails' => '$m = new W; try { $m->save(); } catch (\\Exception) { $a = 1; } return new R($m);',
    'saved by a closure' => '$m = new W; $a = function () use ($m) { $m->save(); }; return new R($m);',
    'saved by code nobody read' => '$m = new W; $a->save($m); return new R($m);',
    'stored, and said not to be' => '$m = W::create([]); $m->wasRecentlyCreated = false; return new R($m);',
    'found, and said to be stored' => '$m = W::first(); $m->wasRecentlyCreated = true; return new R($m);',
    'read again' => 'return new R(W::create([])->fresh());',
    'read again in place' => '$m = W::create([]); $m = $m->fresh(); return new R($m);',
    'written over by one path' => '$m = W::first(); if (1) { $m = W::create([]); } return new R($m);',
    'filled in where there is none' => '$m = W::first(); $m ??= W::create([]); return new R($m);',
    'unpacked over' => '$m = W::create([]); [$m] = $a; return new R($m);',
    'another of the same name in a closure' => '$m = W::create([]); return array_map(fn ($m) => new R($m), $a)[0];',
    'stored where a query finds none' => 'return new R($q->firstOr(fn () => W::create([])));',
    'one branch each' => 'if (1) { return new R(W::first()); } return new R(W::create([]));',
    'one of two in an expression' => 'return new R($a ? W::first() : W::create([]));',
    'stored beside the one it found' => 'W::create([]); $m = W::first(); return new R($m);',
    'handed to a call that may replace it' => '$m = W::create([]); $this->reload($m); return new R($m);',
    'handed to a function that may' => '$m = W::create([]); reload($m); return new R($m);',
    'handed to a closure that may' => '$m = W::create([]); $a = function () use (&$m) { $m = 1; }; $a(); return new R($m);',
    'bound by reference in a list' => '$m = W::create([]); $a = [&$m]; $a[0] = 1; return new R($m);',
    'answered with by code nobody read' => '$m = W::create([]); return $this->respond($m);',
    'one arm by code nobody read' => 'return $a ? $this->respond($a) : new R(W::create([]));',
    'one arm by a method of the resource' => 'return $a ? R::found($a) : new R(W::create([]));',
    'one arm where there is one' => 'return $this->maybe() ?? new R(W::create([]));',
    'one arm of a match' => 'return match (true) { $a => $this->respond($a), default => new R(W::create([])) };',
    'passed through a call' => 'return $this->swap(new R(W::create([])));',
    'given to a call that takes a reference' => '$m = W::create([]); array_push($m, 1); return new R($m);',
    'by a function nobody read' => 'return new R(made());',
    'a class that cannot be loaded beside it' => 'if (1) { \\UnloadableModel::create([]); } return new R(W::create([]));',
    'called where the receiver may be null' => 'return new R($q?->create([]));',
]);

it('takes a model the container hands over for one the action stores when it saves it', function (string $path, array $statuses): void {
    expect(array_keys(createdStatuses('$m->fill([])->save(); return new R($m);', parameters: 'W $m', path: $path)))->toBe($statuses);
})->with([
    'named by no route parameter' => ['api/zz-created', [200, 201]],
    'bound by the route' => ['api/zz-created/{m}', [200]],
]);

it('answers a model returned bare the same way', function (string $body, array $statuses): void {
    expect(array_keys(createdStatuses($body, returns: [new ClassT(Widget::class)])))->toBe($statuses);
})->with([
    'stored' => ['return W::create([]);', [201]],
    'found' => ['return W::first();', [200]],
    'either' => ['return W::firstOrCreate([]);', [200, 201]],
]);

it('keeps the 200 for another answer beside it, and for no other status', function (array $beside, array $statuses): void {
    expect(array_keys(createdStatuses('return new R(W::create([]));', returns: [...$beside, new ClassT(ReleaseResource::class)])))->toBe($statuses);
})->with([
    'another body' => [[new ArrayShapeT([new ArrayShapeField('queued', ScalarT::bool())])], [200, 201]],
    'an error' => [[new ClassT('Illuminate\\Http\\JsonResponse', [new ArrayShapeT([]), new LiteralT(409)])], [201]],
]);

it('keeps the status the code states', function (): void {
    $stated = new ClassT('Illuminate\\Http\\JsonResponse', [new ClassT(ReleaseResource::class), new LiteralT(200)]);

    expect(array_keys(createdStatuses('return (new R(W::create([])))->response()->setStatusCode(200);', returns: [$stated])))->toBe([200]);
});

it('asks what is stored, not which method the request has', function (): void {
    expect(array_keys(createdStatuses('return new R(W::create([]));', 'get')))->toBe([201]);
});

it('sends the same body under both statuses', function (): void {
    $responses = createdStatuses('return new R(W::firstOrCreate([]));', 'put');
    $body = static fn (int $status): array => array_diff_key($responses[$status]['content']['application/json']['schema'], ['x-docuccino' => true]);

    expect($body(201))->toBe($body(200));
});

it('leaves an action whose return nobody read as inferred', function (): void {
    expect(array_keys(createdStatuses('return $a;', returns: [new UnknownT('nothing')])))->toBe([200]);
});

it('rebuilds the route when the model it stores changes, and only then', function (): void {
    $dir = fragmentCacheDir('created-model');
    mkdir($dir, recursive: true);
    $model = 'StoredModel'.getmypid();
    file_put_contents($dir.'/model.php', "<?php class {$model} extends \\Illuminate\\Database\\Eloquent\\Model {}");
    file_put_contents($dir.'/action.php', '<?php class Stores'.$model.' { public function act() { $m = \\'.$model.'::create([]); return new \\'.ReleaseResource::class.'($m); } }');
    require $dir.'/model.php';
    require $dir.'/action.php';

    $action = 'Stores'.$model;
    $engine = static fn (): TypeEngine => WorkbenchEngine::make(
        analysisOverrides: [$action.'::act' => new ActionAnalysis(returns: [new ReturnSite(new ClassT(ReleaseResource::class), new SourceLocation(''))])],
        traceOverrides: [$action.'::act' => TraceScript::forMethod((string) realpath($dir.'/action.php'), $action, 'act')],
    );
    $build = static function () use ($action, $engine): array {
        $result = localityBuild(static fn (Router $router) => $router->post('api/zz-created', [$action, 'act']), $engine, $counting);

        return [array_keys(emittedArray($result)['paths']['/api/zz-created']['post']['responses']), $counting->analyzeCount];
    };

    [$cold] = $build();
    [$warm, $analysed] = $build();
    file_put_contents($dir.'/model.php', ' // changed', FILE_APPEND);
    [, $again] = $build();

    expect($cold)->toContain(201)->not->toContain(200)
        ->and($warm)->toBe($cold)
        ->and($analysed)->toBe(0)
        ->and($again)->toBeGreaterThan(0);

    removeFragmentCacheDirs('created-model');
});
