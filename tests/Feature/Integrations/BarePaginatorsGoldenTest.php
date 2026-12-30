<?php

declare(strict_types=1);

use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Tests\Fixtures\Pagination\BarePagesController;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AuthorData;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\PaginationEngine;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Router;

/*
 * A paginator sent with no resource collection around it: no other golden holds one. The simple page is not
 * here, because its members depend on the installed Laravel; PaginatorTypeToSchemaTest checks it against that.
 */
$engine = static function (): TypeEngine {
    $page = static fn (DType $item, string $class = LengthAwarePaginator::class): ClassT => new ClassT($class, [ScalarT::int(), $item]);
    $sent = [
        'authors' => [$page(new ClassT(AuthorData::class)), 'paginate(15)'],
        'authorFeed' => [$page(new ClassT(AuthorData::class), CursorPaginator::class), 'cursorPaginate(15)'],
        'articles' => [$page(new ClassT(PaginationEngine::ARTICLE_RESOURCE)), 'paginate(15)'],
        'labels' => [new ClassT(JsonResponse::class, [
            new ArrayShapeT([new ArrayShapeField('labels', $page(new ArrayShapeT([new ArrayShapeField('label', ScalarT::string())])))]),
            new LiteralT(200),
        ]), 'paginate(15)'],
    ];

    $analyses = $traces = [];
    foreach ($sent as $action => [$type, $terminal]) {
        $analyses[BarePagesController::class.'::'.$action] = new ActionAnalysis(returns: [new ReturnSite($type, new SourceLocation(''))]);
        $traces[BarePagesController::class.'::'.$action] = TraceScript::forChain('$q->'.$terminal, Builder::class);
    }

    return WorkbenchEngine::make(
        classOverrides: [AuthorData::class => new ClassMetadata(AuthorData::class, [
            new PropertyMetadata('name', ScalarT::string()),
            new PropertyMetadata('email', ScalarT::string()),
        ])],
        analysisOverrides: $analyses,
        traceOverrides: $traces,
    );
};

$routes = static function (Router $router): void {
    $router->get('api/zz-authors', [BarePagesController::class, 'authors']);
    $router->get('api/zz-author-feed', [BarePagesController::class, 'authorFeed']);
    $router->get('api/zz-articles', [BarePagesController::class, 'articles']);
    $router->get('api/zz-labels', [BarePagesController::class, 'labels']);
};

it('emits the pages paginators send byte-identically to their committed golden', function () use ($engine, $routes): void {
    bootLaravelData('data');

    assertGolden('bare-paginators.uir.json', (new UirEmitter)->emit(localityBuild($routes, $engine)->document));
});

it('publishes the same from a bundle', function () use ($engine, $routes): void {
    bootLaravelData('data');

    BundledBuild::expectGolden('bare-paginators.uir.json', static fn (): GenerationResult => localityBuild($routes, $engine));
});
