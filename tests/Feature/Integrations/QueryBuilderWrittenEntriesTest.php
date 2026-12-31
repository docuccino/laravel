<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Context\AttributeSet;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Context\RouteDescriptor;
use Docuccino\Core\Extensions\ResolvedExtensions;
use Docuccino\Core\Inference\ActionRef;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderParametersExtension;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\UntypedGadgetList;
use Docuccino\Laravel\Tests\Support\TraceScript;

/**
 * An allow-list whose entries depend on the request: whatever some request may name is documented, and a list
 * which could not be read in full is never published as if it were.
 *
 * @return array{0: array<string, array<string, mixed>>, 1: int}
 */
function writtenEntries(string $calls): array
{
    $context = new RouteContext(
        route: new RouteDescriptor(['GET'], 'api/gadgets'),
        actionRef: new ActionRef('', 'App\\Gadgets', 'index'),
        attributes: new AttributeSet([]),
        engine: new StubTypeEngine(traces: ['App\\Gadgets::index' => TraceScript::forChain('QueryBuilder::for(\\Workbench\\App\\Models\\Gadget::class)'.$calls.'->paginate()')]),
        extensions: new ResolvedExtensions(typeToSchema: DefaultTypeMappers::all()),
        document: new DocumentConfig('default', []),
    );
    $operation = new OperationDraft;
    (new QueryBuilderParametersExtension)->handle($operation, $context);

    $byName = [];
    foreach ($operation->freeze()->parameters as $parameter) {
        $byName[(string) $parameter->name] = $parameter->toArray();
    }

    return [$byName, count(diagnosticsCoded($context->components->diagnostics(), 'query-builder.unresolved-entry'))];
}

it('offers every include a condition may add', function (string $argument, array $names): void {
    [$parameters, $unresolved] = writtenEntries('->allowedIncludes('.$argument.')');

    // Beside each relation the package offers its count and whether it exists.
    $written = array_values(preg_grep('/(Count|Exists)$/', $parameters['include']['schema']['items']['enum'], PREG_GREP_INVERT) ?: []);

    expect($written)->toBe($names)
        ->and($unresolved)->toBe(0);
})->with([
    'a filtered list, spread' => ["...array_filter(['maker', \$staff ? 'parts' : null])", ['maker', 'parts']],
    'a filtered list, passed' => ["array_filter(['maker', \$staff ? 'parts' : false])", ['maker', 'parts']],
    'filtered by a callback' => ["array_filter(['maker', 'parts'], fn (\$name) => \$user->may(\$name))", ['maker', 'parts']],
    'renumbered' => ["array_values(array_filter(['maker', \$staff ? 'parts' : null]))", ['maker', 'parts']],
    'merged' => ["array_merge(['maker'], \$staff ? ['parts'] : [])", ['maker', 'parts']],
    'a spread inside the list' => ["['maker', ...(\$staff ? ['parts', 'price'] : [])]", ['maker', 'parts', 'price']],
    'one list or another' => ["\$staff ? ['maker', 'parts'] : ['maker']", ['maker', 'parts']],
    'one entry or another' => ["\$staff ? 'parts' : 'maker'", ['parts', 'maker']],
    'conditions in one another' => ["array_filter([\$a ? 'maker' : (\$b ? 'parts' : null)])", ['maker', 'parts']],
    'a factory' => ["...array_filter([\$staff ? AllowedInclude::relationship('parts') : null, 'maker'])", ['parts', 'maker']],
]);

it('does not publish the entries it read as the whole list where one could not be', function (string $argument): void {
    [$parameters, $unresolved] = writtenEntries('->allowedIncludes('.$argument.')');

    expect(json_encode($parameters['include']['schema']))->not->toContain('enum')
        ->and($unresolved)->toBe(1);
})->with([
    'an entry in a condition' => ["...array_filter(['maker', \$staff ? \$dynamic : null])"],
    'a list beside a written one' => ["array_merge(['maker'], \$dynamic)"],
    'a spread inside the list' => ["['maker', ...\$dynamic]"],
    'a function nobody knows' => ["'maker', ...array_map(\$f, ['parts'])"],
    'lists that are spread themselves' => ["'maker', ...array_merge(...\$lists)"],
]);

it('does not call both sides of a condition the default sort', function (): void {
    [$parameters] = writtenEntries("->allowedSorts('name', 'price')->defaultSort(\$staff ? 'name' : 'price')");

    expect($parameters['sort']['schema']['items']['enum'])->toBe(['name', '-name', 'price', '-price'])
        ->and($parameters['sort']['schema'])->not->toHaveKey('default');
});

it('says only that it filters where the condition picks how', function (): void {
    [$parameters] = writtenEntries("->allowedFilters(\$staff ? AllowedFilter::partial('status') : AllowedFilter::exact('status'))");

    expect($parameters['filter[status]']['schema'])->toMatchArray(['type' => 'string'])->not->toHaveKey('enum');
});

it('allows the values a filter ignores beside those of its column', function (string $calls, array $ignored): void {
    [$parameters] = writtenEntries('->allowedFilters('.$calls.')');
    $value = $parameters['filter[status]']['schema']['items'];

    // The package drops an ignored value instead of comparing with it, so a request sending one is no mistake.
    expect($value['anyOf'][0]['enum'])->not->toBeEmpty()
        ->and($value['anyOf'][1]['enum'])->toBe($ignored)
        ->and($parameters['filter[status]']['description'])->toContain('Sending `'.implode('` or `', $ignored).'` applies no filter.');
})->with([
    'one' => ["AllowedFilter::exact('status')->ignore('any')", ['any']],
    'several, before a default' => ["AllowedFilter::exact('status')->ignore('any', 0)->default('active')", ['any', '0']],
    'a list, and null, which is what no value is' => ["AllowedFilter::exact('status')->ignore(['any', null], true)", ['any', 'true']],
    'one call after another' => ["AllowedFilter::exact('status')->ignore('any')->ignore('all')", ['any', 'all']],
]);

it('claims no values where an ignored one could not be read', function (): void {
    [$parameters] = writtenEntries("->allowedFilters(AllowedFilter::exact('status')->ignore(\$dynamic))");

    expect($parameters['filter[status]']['schema'])->toMatchArray(['type' => 'string'])->not->toHaveKey('enum');
});

it('does not type a filter by its column where the value may hold an operator', function (): void {
    [$parameters] = writtenEntries("->allowedFilters(AllowedFilter::custom('status', new \\Docuccino\\Laravel\\Tests\\Fixtures\\QueryBuilder\\ScoreRangeFilter), AllowedFilter::exact('status_too', 'status'))");

    expect($parameters['filter[status]']['schema'])->not->toHaveKey('enum')->not->toHaveKey('type')
        // The column does have an enum to be typed by.
        ->and($parameters['filter[status_too]']['schema']['items'])->toHaveKey('enum');
});

it('keys an operation on a class it builds, whether or not that holds a builder yet', function (): void {
    $context = new RouteContext(
        route: new RouteDescriptor(['GET'], 'api/gadgets'),
        actionRef: new ActionRef('', 'App\\Gadgets', 'index'),
        attributes: new AttributeSet([]),
        engine: new StubTypeEngine(traces: ['App\\Gadgets::index' => TraceScript::forBody('return (new \\'.UntypedGadgetList::class.')->query()->paginate();', callTypes: [])]),
        extensions: new ResolvedExtensions(typeToSchema: DefaultTypeMappers::all()),
        document: new DocumentConfig('default', []),
    );
    (new QueryBuilderParametersExtension)->handle(new OperationDraft, $context);

    expect($context->dependencies()->files())->toContain((new ReflectionClass(UntypedGadgetList::class))->getFileName());
});

it('reads a query class written as an application would, on the real engine', function (string $action, array $filters, array $sorts, array $includes, ?string $size): void {
    $harvest = FixtureRunner::traceQbEnrich('app/Http/Controllers/ListingQueryClassController.php', 'App\\Http\\Controllers\\ListingQueryClassController', $action);

    expect($harvest['subjectModel'])->toBe('App\\Models\\Listing')
        ->and(array_column($harvest['filters'], 'typeColumn', 'name'))->toBe($filters)
        ->and($harvest['filters'][0]['values'])->toBe(['open', 'closed', 'draft'])
        ->and($harvest['sorts'])->toBe($sorts)
        ->and($harvest['includes'])->toBe($includes)
        ->and($harvest['pageSizeKey'])->toBe($size)
        ->and($harvest['unresolved'])->toBe([])
        ->and(array_map(basename(...), $harvest['dependencyFiles']))->toContain(match ($action) {
            'reader' => 'ListingQuery.php',
            'injected', 'built' => 'ListingList.php',
            default => 'ListingQueryClassController.php',
        });
})->with([
    'one that is a builder' => ['reader', ['status' => 'status', 'title' => null, 'views' => null], ['title', 'views', 'created'], ['employer', 'notesCount'], null],
    'one that holds a builder, injected' => ['injected', ['status' => 'status'], ['title'], ['employer'], 'per_page'],
    'one that holds a builder, built by the action' => ['built', ['status' => 'status'], ['title'], ['employer'], 'per_page'],
    'a query beside a class whose parent is not installed' => ['exported', ['status' => 'status'], ['title'], ['employer'], 'per_page'],
    'after a property of such a class' => ['named', ['status' => 'status'], ['title'], ['employer'], 'per_page'],
    'with a page size such a class gives' => ['sized', ['status' => 'status'], ['title'], ['employer'], null],
])->group('fixture');

it('keeps the filters beside one whose enum cannot be loaded, on the real engine', function (): void {
    // The server never loads the enum to take `filter[id]`.
    $harvest = FixtureRunner::traceQbEnrich('app/Http/Controllers/ListingQueryClassController.php', 'App\\Http\\Controllers\\ListingQueryClassController', 'graded');

    expect(array_column($harvest['filters'], 'name'))->toBe(['title', 'views', 'id'])
        ->and($harvest['unresolved'])->toBe([]);
})->group('fixture');
