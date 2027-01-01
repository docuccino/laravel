<?php

declare(strict_types=1);

use Docuccino\Core\Document\UirDocument;
use Docuccino\Core\Emit\OpenApi32Emitter;
use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\ListT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\KeptLedgerController;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Http\Controllers\LedgerQueryController;
use Workbench\App\Models\Form;
use Workbench\App\Models\Ledger;

/*
 * What `allowedFields()` does to the body: a request naming the fields it wants is sent those alone.
 */

/** @return array{array<string, mixed>, array<string, mixed>} the document, and its one 200 schema */
function sparseFieldsetBuild(string $calls, DType $returned, ?string $chain = null): array
{
    $engine = static fn (): TypeEngine => WorkbenchEngine::make(
        classOverrides: [Ledger::class => new ClassMetadata(Ledger::class, [
            new PropertyMetadata('reference', ScalarT::string()),
            new PropertyMetadata('opened_at', ScalarT::string()),
            new PropertyMetadata('entries', new ListT(new ClassT(Form::class))),
        ]), Form::class => new ClassMetadata(Form::class, [
            new PropertyMetadata('title', ScalarT::string()),
            new PropertyMetadata('ledger', new ClassT(Ledger::class)),
        ])],
        analysisOverrides: [LedgerQueryController::class.'::index' => new ActionAnalysis(returns: [new ReturnSite($returned, new SourceLocation(''))])],
        traceOverrides: [LedgerQueryController::class.'::index' => TraceScript::forChain($chain ?? 'QueryBuilder::for(\\'.Ledger::class.'::class)'.$calls)],
    );
    $document = localityBuild(static function (Router $router): void {
        $router->get('api/ledgers', [LedgerQueryController::class, 'index']);
    }, $engine)->document->toArray();

    return [$document, $document['paths']['/api/ledgers']['get']['responses']['200']['content']['application/json']['schema']];
}

function sparseFieldsetTables(): void
{
    config()->set('database.default', 'sparse');
    config()->set('database.connections.sparse', ['driver' => 'sqlite', 'database' => ':memory:']);
    Schema::create('ledgers', static function (Blueprint $table): void {
        $table->id();
        $table->string('reference');
        $table->string('opened_at');
        $table->timestamps();
    });
    Schema::create('forms', static function (Blueprint $table): void {
        $table->id();
        $table->integer('ledger_id');
        $table->string('title')->default('');
        $table->timestamps();
    });
    Ledger::query()->create(['reference' => 'A1', 'opened_at' => '2026-01-01']);
    DB::table('forms')->insert(['ledger_id' => 1]);
}

it('requires no member of a model whose fields a request may choose', function (DType $returned, Closure $model) {
    [$document, $schema] = sparseFieldsetBuild('->allowedFields("reference", "opened_at")->get()', $returned);
    $published = $model($schema, $document);

    expect($published['$ref'])->toBe('#/components/schemas/LedgerSparse')
        ->and(resolveSchema($document, $published))->not->toHaveKey('required')
        ->and(array_keys(resolveSchema($document, $published)['properties']))->toContain('reference', 'opened_at');
})->with([
    'one' => [new ClassT(Ledger::class), static fn (array $schema): array => $schema],
    'a list' => [new ListT(new ClassT(Ledger::class)), static fn (array $schema): array => $schema['items']],
    'a page' => [
        new ClassT(LengthAwarePaginator::class, [ScalarT::int(), new ClassT(Ledger::class)]),
        static fn (array $schema, array $document): array => resolveSchema($document, $schema)['properties']['data']['items'],
    ],
    'under a key' => [
        new ArrayShapeT([new ArrayShapeField('ledgers', new ListT(new ClassT(Ledger::class)))]),
        static fn (array $schema): array => $schema['properties']['ledgers']['items'],
    ],
]);

it('sends the fields asked for alone, under the name published', function (): void {
    sparseFieldsetTables();
    [$document] = sparseFieldsetBuild('->allowedFields("reference", "opened_at")->get()', new ListT(new ClassT(Ledger::class)));
    $names = array_column($document['paths']['/api/ledgers']['get']['parameters'], 'name');
    expect($names)->toBe(['fields']);

    parse_str($names[0].'=reference', $query);
    $sent = QueryBuilder::for(Ledger::class, Request::create('/', 'GET', $query))->allowedFields('reference', 'opened_at')->get()->toArray();

    expect($sent)->toBe([['reference' => 'A1']]);
});

it('takes each parameter of the fields as it is documented', function (): void {
    sparseFieldsetTables();
    [$document] = sparseFieldsetBuild('->allowedFields("id", "reference", "entries.ledger_id")->allowedIncludes("entries")->get()', new ListT(new ClassT(Ledger::class)));
    $sent = [];
    foreach (['fields' => 'id,reference', 'fields[entries]' => 'ledger_id'] as $name => $columns) {
        expect(array_column($document['paths']['/api/ledgers']['get']['parameters'], 'name'))->toContain($name);
        parse_str($name.'='.$columns.'&include=entries', $query);
        $sent[$name] = QueryBuilder::for(Ledger::class, Request::create('/', 'GET', $query))
            ->allowedFields('id', 'reference', 'entries.ledger_id')->allowedIncludes('entries')->get()->toArray()[0];
    }

    expect(array_keys($sent['fields']))->toBe(['id', 'reference', 'entries'])
        ->and($sent['fields[entries]']['entries'])->toBe([['ledger_id' => 1]]);
});

it('publishes one sparse model however often a body refers to it', function (): void {
    $ledger = new ClassT(Ledger::class);
    [$document, $schema] = sparseFieldsetBuild('->allowedFields("reference")->get()', new ArrayShapeT([new ArrayShapeField('first', $ledger), new ArrayShapeField('last', $ledger)]));

    expect($schema['properties']['first']['$ref'])->toBe('#/components/schemas/LedgerSparse')
        ->and($schema['properties']['last'])->toBe($schema['properties']['first'])
        ->and(array_filter(array_keys($document['components']['schemas']), static fn (string $name): bool => str_starts_with($name, 'LedgerSparse')))->toHaveCount(1);
});

it('keeps a shape no route sends for the trail alone, and out of what a client is generated from', function (string $fields, DType $returned, array $whole): void {
    [$document] = sparseFieldsetBuild('->allowedFields('.$fields.')->get()', $returned);
    $emitted = json_decode((new OpenApi32Emitter)->emit(UirDocument::fromArray($document)), true, flags: JSON_THROW_ON_ERROR);

    expect($document['components']['schemas'])->toHaveKeys($whole)
        ->and(array_intersect($whole, array_keys($emitted['components']['schemas'])))->toBe([])
        ->and(array_filter(array_keys($emitted['components']['schemas']), static fn (string $name): bool => str_starts_with($name, 'LedgerSparse')))->not->toBe([]);
})->with([
    'a page' => ['"reference", "entries.id"', new ClassT(LengthAwarePaginator::class, [ScalarT::int(), new ClassT(Ledger::class)]), ['Ledger', 'LedgerPaginator']],
    'a model' => ['"entries.id"', new ClassT(Ledger::class), ['Ledger']],
]);

it('leaves the model as it is where no field can be chosen', function (string $chain): void {
    [$document, $schema] = sparseFieldsetBuild($chain, new ClassT(Ledger::class));

    expect($schema['$ref'])->toBe('#/components/schemas/Ledger')
        ->and($document['components']['schemas']['Ledger']['required'])->toContain('reference');
})->with(['no list' => '->allowedSorts("reference")->get()', 'an empty list' => '->allowedFields()->get()']);

it('requires no member of a model below, whichever way its table is named', function (string $field, string $include, array $config, array $query): void {
    sparseFieldsetTables();
    config()->set('query-builder', [...(array) config('query-builder'), ...$config]);

    [$document, $schema] = sparseFieldsetBuild('->allowedFields("'.$field.'")->allowedIncludes("'.$include.'")->get()', new ClassT(Ledger::class));
    $ledger = resolveSchema($document, $schema);
    $form = resolveSchema($document, $ledger['properties']['entries']['items']);

    $sent = QueryBuilder::for(Ledger::class, Request::create('/', 'GET', ['include' => $include, 'fields' => $query]))
        ->allowedFields($field)->allowedIncludes($include)->get()->toArray()[0];

    // The related form comes with the one column asked for. The entry may name the ledger's own table as well as a
    // relation's, so nothing is required of the ledger either, though it comes whole here.
    expect(array_keys($sent['entries'][0]))->toBe(['ledger_id'])
        ->and($sent)->toHaveKeys(['reference', 'opened_at'])
        ->and($schema['$ref'])->toBe('#/components/schemas/LedgerSparseWithRelations')
        ->and($ledger)->not->toHaveKey('required')
        ->and($form)->not->toHaveKey('required')
        ->and($form['properties'])->toHaveKey('title');
})->with([
    'the plural of the relation' => ['entries.ledger_id', 'entries', [], ['entries' => 'ledger_id']],
    'the relation as written' => ['entries.ledger_id', 'entries', ['convert_relation_names_to_snake_case_plural' => false], ['entries' => 'ledger_id']],
    'the table of the relation' => ['forms.ledger_id', 'entries', ['convert_relation_table_name_strategy' => 'none'], ['forms' => 'ledger_id']],
]);

it('requires no member of a model two relations below', function (): void {
    [$document, $schema] = sparseFieldsetBuild('->allowedFields("entries.ledgers.reference")->allowedIncludes("entries.ledger")->get()', new ClassT(Ledger::class));
    $form = resolveSchema($document, resolveSchema($document, $schema)['properties']['entries']['items']);

    expect($form)->not->toHaveKey('required')
        ->and($form['properties']['ledger']['$ref'])->toBe('#/components/schemas/LedgerSparseWithRelations')
        ->and(resolveSchema($document, $form['properties']['ledger']))->not->toHaveKey('required');
});

it('says so where the list could not be read whole', function (): void {
    [, $schema] = sparseFieldsetBuild('->allowedFields($anything)->get()', new ClassT(Ledger::class));

    expect($schema['$ref'])->toBe('#/components/schemas/LedgerSparseWithRelations');
});

it('gives both forms of a model the same names, whichever route is met first and on a warm build', function (): void {
    $engine = static fn (): TypeEngine => WorkbenchEngine::make(
        classOverrides: [Ledger::class => new ClassMetadata(Ledger::class, [new PropertyMetadata('reference', ScalarT::string())])],
        analysisOverrides: array_fill_keys([LedgerQueryController::class.'::index', KeptLedgerController::class.'::show'], new ActionAnalysis(returns: [new ReturnSite(new ClassT(Ledger::class), new SourceLocation(''))])),
        traceOverrides: [LedgerQueryController::class.'::index' => TraceScript::forChain('QueryBuilder::for(\\'.Ledger::class.'::class)->allowedFields("reference")->get()')],
    );
    $sparse = static fn (Router $router) => $router->get('api/a-ledgers', [LedgerQueryController::class, 'index']);
    $whole = static fn (string $uri): Closure => static fn (Router $router) => $router->get($uri, [KeptLedgerController::class, 'show']);

    foreach (['api/0-ledger', 'api/z-ledger'] as $uri) {
        $document = assertWarmEqualsCold($sparse, static function (Router $router) use ($sparse, $whole, $uri): void {
            $whole($uri)($router);
            $sparse($router);
        }, $engine)->document->toArray();
        $refs = array_map(static fn (string $path): string => $document['paths'][$path]['get']['responses']['200']['content']['application/json']['schema']['$ref'], ['/api/a-ledgers', '/'.$uri]);

        expect($refs)->toBe(['#/components/schemas/LedgerSparse', '#/components/schemas/Ledger'])
            ->and($document['components']['schemas']['Ledger']['required'])->toContain('reference')
            ->and($document['components']['schemas']['LedgerSparse'])->not->toHaveKey('required');
    }
});

it('reads a member by its place, whatever it is called', function (string $member): void {
    $ledger = new ClassT(Ledger::class);
    [, $schema] = sparseFieldsetBuild('->allowedFields("reference")->get()', new ArrayShapeT([new ArrayShapeField($member, $ledger), new ArrayShapeField('all', new ListT($ledger))]));

    expect($schema['properties'][$member]['$ref'])->toBe('#/components/schemas/LedgerSparse')
        ->and($schema['properties']['all']['items']['$ref'])->toBe('#/components/schemas/LedgerSparse');
})->with(['default', 'example', 'examples', 'enum', 'const', 'x-docuccino', '$ref']);

it('requires no member of any model where the one the query reads is not known', function (string $fields, string $name, string $entry): void {
    config()->set('query-builder.parameters.fields', 'fields');
    [$document] = sparseFieldsetBuild('->get()', new ClassT(Ledger::class), chain: 'QueryBuilder::for($anything)->allowedFields('.$fields.')->get()');
    $operation = $document['paths']['/api/ledgers']['get'];
    $schema = $operation['responses']['200']['content']['application/json']['schema'];

    expect(array_column($operation['parameters'], 'name'))->toContain('fields')
        ->and($schema['$ref'])->toBe('#/components/schemas/'.$name)
        ->and(resolveSchema($document, $schema))->not->toHaveKey('required')
        ->and(resolveSchema($document, $schema)['properties']['entries']['items']['$ref'])->toBe('#/components/schemas/'.$entry);
})->with([
    'its own' => ['"reference"', 'LedgerSparse', 'Form'],
    'those of another table too' => ['"reference", "entries.id"', 'LedgerSparseWithRelations', 'FormSparseWithRelations'],
]);

it('makes the answer sparse wherever it documents the fields, and nowhere else', function (string $chain): void {
    [$document, $schema] = sparseFieldsetBuild('', new ClassT(Ledger::class), chain: $chain);
    $names = array_column($document['paths']['/api/ledgers']['get']['parameters'] ?? [], 'name');

    expect(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'fields')) !== [])
        ->toBe(str_contains($schema['$ref'], 'Sparse'));
})->with(static function (): iterable {
    foreach (['\\'.Ledger::class.'::class', '$anything'] as $subject) {
        foreach (['', '->allowedFields()', '->allowedFields("id")', '->allowedFields("ledgers.id")', '->allowedFields("id", "entries.id")', '->allowedFields("id", $more)'] as $fields) {
            yield $subject.$fields => ['QueryBuilder::for('.$subject.')->allowedSorts("id")'.$fields.'->get()'];
        }
    }
});

it('locks the document of routes that let a request choose fields, beside one that does not', function (): void {
    $engine = static fn (): TypeEngine => WorkbenchEngine::make(
        classOverrides: [Ledger::class => new ClassMetadata(Ledger::class, [
            new PropertyMetadata('reference', ScalarT::string()),
            new PropertyMetadata('opened_at', ScalarT::string()),
            new PropertyMetadata('entries', new ListT(new ClassT(Form::class))),
        ]), Form::class => new ClassMetadata(Form::class, [new PropertyMetadata('title', ScalarT::string())])],
        analysisOverrides: [
            LedgerQueryController::class.'::index' => new ActionAnalysis(returns: [new ReturnSite(new ClassT(LengthAwarePaginator::class, [ScalarT::int(), new ClassT(Ledger::class)]), new SourceLocation(''))]),
            KeptLedgerController::class.'::show' => new ActionAnalysis(returns: [new ReturnSite(new ClassT(Ledger::class), new SourceLocation(''))]),
            KeptLedgerController::class.'::latest' => new ActionAnalysis(returns: [new ReturnSite(new ClassT(Ledger::class), new SourceLocation(''))]),
        ],
        traceOverrides: [
            LedgerQueryController::class.'::index' => TraceScript::forChain('QueryBuilder::for(\\'.Ledger::class.'::class)->allowedFields("reference", "opened_at", "entries.id")->allowedIncludes("entries")->paginate()'),
            KeptLedgerController::class.'::latest' => TraceScript::forChain('QueryBuilder::for(\\'.Ledger::class.'::class)->allowedFields("reference", "opened_at")->firstOrFail()'),
        ],
    );
    $routes = static function (Router $router): void {
        $router->get('api/ledgers', [LedgerQueryController::class, 'index']);
        $router->get('api/ledgers/latest', [KeptLedgerController::class, 'latest']);
        $router->get('api/ledgers/{id}', [KeptLedgerController::class, 'show']);
    };

    assertGolden('sparse-fieldsets.uir.json', (new UirEmitter)->emit(assertWarmEqualsCold($routes, $routes, $engine)->document));
});
