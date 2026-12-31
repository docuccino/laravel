<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Inference\ActionRef;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Laravel\Integrations\QueryBuilder\QbBuilderRoots;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderTraceVisitor;
use Docuccino\Laravel\Tests\Fixtures\BuildFailure\OrphanController;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\GadgetList;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\GadgetListQuery;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\InjectedGadgetController;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\LooseGadgetQuery;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\NamedGadgets;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\UntypedGadgetList;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Illuminate\Http\Request;

/**
 * Which actions get a second trace root, over every parameter shape reflection can hand back. The rule is
 * deliberately narrow — a `Spatie\QueryBuilder\QueryBuilder` subclass that declares a constructor of its
 * own, or a class that holds a builder — so an action is never opened up beyond the builder it is handed.
 */
function rootSymbols(string $method): array
{
    $roots = QbBuilderRoots::forAction(new ActionRef(
        (string) (new ReflectionClass(InjectedGadgetController::class))->getFileName(),
        InjectedGadgetController::class,
        $method,
    ));

    return array_map(static fn (ActionRef $root): string => $root->symbol(), $roots);
}

it('seeds a root per injected builder subclass, and nothing else', function (string $method, array $symbols): void {
    expect(rootSymbols($method))->toBe($symbols);
})->with([
    'self-configuring subclass' => ['index', [GadgetListQuery::class.'::__construct']],
    'a class that holds a builder' => ['holder', [GadgetList::class.'::__construct']],
    'a class whose parent holds one' => ['inheritor', [NamedGadgets::class.'::__construct']],
    // Deduped: the same constructor traced twice would harvest its allow-lists twice.
    'the same subclass twice' => ['pair', [GadgetListQuery::class.'::__construct']],
    // The package's own constructor configures nothing this documents.
    'subclass with no constructor of its own' => ['bare', []],
    // A container-injected service and a scalar are not an invitation to trace anything.
    'request + scalar parameters' => ['requestOnly', []],
    'no parameters at all' => ['noParameters', []],
]);

it('points the root at the constructor, in the file that declares it', function (): void {
    $roots = QbBuilderRoots::forAction(new ActionRef('', InjectedGadgetController::class, 'index'));

    expect($roots)->toHaveCount(1)
        ->and($roots[0]->class)->toBe(GadgetListQuery::class)
        ->and($roots[0]->method)->toBe('__construct')
        ->and($roots[0]->file)->toBe((new ReflectionClass(GadgetListQuery::class))->getFileName())
        ->and($roots[0]->line)->toBeGreaterThan(0);
});

it('seeds nothing when the action cannot be reflected', function (?string $class, string $method): void {
    expect(QbBuilderRoots::forAction(new ActionRef('routes/api.php', $class, $method)))->toBe([]);
})->with([
    // A closure route has no class to reflect.
    'closure route' => [null, '{closure}'],
    'unknown class' => ['App\\Nope\\MissingController', 'index'],
    'unknown method' => [InjectedGadgetController::class, 'missing'],
]);

it('hands back every class it asked about, those that hold no builder included', function (): void {
    $visitor = new QueryBuilderTraceVisitor;
    TraceScript::forBody('(new \\'.UntypedGadgetList::class.')->query()->paginate();', callTypes: [])($visitor);
    $asked = QbBuilderRoots::trace(new ActionRef('', InjectedGadgetController::class, 'requestOnly'), $visitor, static fn () => null);

    // Typing its property as a builder, or making what it holds one, changes the answer, so a warm build
    // has to notice either file.
    expect($asked)->toContain(Request::class, UntypedGadgetList::class, LooseGadgetQuery::class);
});

it('passes over a class it cannot load, and reads the ones built beside it', function (): void {
    $visitor = new QueryBuilderTraceVisitor;
    TraceScript::forBody('new \\'.OrphanController::class.'; (new \\'.GadgetList::class.')->query->count();', callTypes: [])($visitor);
    $walked = [];
    QbBuilderRoots::trace(new ActionRef('', InjectedGadgetController::class, 'noParameters'), $visitor, static function (ActionRef $root) use (&$walked): void {
        $walked[] = $root->symbol();
    });

    expect($walked)->toBe([GadgetList::class.'::__construct'])
        ->and(DeclarationFiles::of(OrphanController::class))->toBe([]);
});

it('hands back a class a property of which was read, however the walk came by it', function (): void {
    $visitor = new QueryBuilderTraceVisitor;
    TraceScript::forBody('return $list->query->get();', ['list' => new ClassT(UntypedGadgetList::class)], [])($visitor);
    $asked = QbBuilderRoots::trace(new ActionRef('', InjectedGadgetController::class, 'noParameters'), $visitor, static fn () => null);

    // What declares the property says whether it is a query, so its file is one the answer depends on.
    expect($asked)->toContain(UntypedGadgetList::class);
});

it('walks a builder that is only handed on', function (string $body, string $method, string $class): void {
    $visitor = new QueryBuilderTraceVisitor;
    TraceScript::forBody($body, callTypes: [])($visitor);
    $walked = [];
    QbBuilderRoots::trace(new ActionRef('', InjectedGadgetController::class, $method), $visitor, static function (ActionRef $root) use (&$walked): void {
        $walked[] = $root->symbol();
    });

    expect($walked)->toBe([$class.'::__construct']);
})->with([
    'one an injected class holds' => ['return \App\GadgetResource::collection($list->query);', 'holder', GadgetList::class],
    'one built in place' => ['return \App\GadgetResource::collection(new \\'.GadgetListQuery::class.');', 'noParameters', GadgetListQuery::class],
]);
