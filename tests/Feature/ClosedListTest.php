<?php

declare(strict_types=1);

use Docuccino\Attributes\BodyParameter;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Validation\DeclaredBodyFields;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Facts\ParameterFactReader;
use Docuccino\Core\Facts\ValueReader;
use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\TypeGrammar\TypeStringParser;
use Docuccino\Inference\PhpStan\Metadata\ClassMetadataFactory;
use Docuccino\Laravel\Tests\Fixtures\ClosedLists\ShipmentController;
use Docuccino\Laravel\Tests\Fixtures\ClosedLists\ShipmentData;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\TraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;

/*
 * The closed list an author vouches for: `enum:` on a parameter or a body field, `#[Enum]` on a property. It is
 * published as every other enum is, because a client generator cannot tell who said it.
 */

afterEach(fn () => removeFragmentCacheDirs('closed-lists'));

$document = static function (string $naming = 'names'): array {
    app()->instance(TypeEngine::class, WorkbenchEngine::make(classOverrides: [
        ShipmentData::class => (new ClassMetadataFactory)->forClass(new ClassRef(ShipmentData::class)),
    ]));
    app('router')->post('api/shipments/{carrier}', [ShipmentController::class, 'store']);
    setBuild('documents.default.representation.enums.naming', $naming);

    return stripDocuccinoRecursive(generateDocument()->document->toArray());
};

$list = static fn (string $type, array $values, array $names = []): array => ['type' => $type, 'enum' => $values]
    + ($names === [] ? [] : ['x-enum-varnames' => $names, 'x-enumNames' => $names]);

it('publishes the values of a parameter, with the names a client needs', function () use ($document, $list): void {
    $operation = $document()['paths']['/api/shipments/{carrier}']['post'];
    $schemas = array_column($operation['parameters'], 'schema', 'name');

    expect($schemas)->toEqual([
        'carrier' => $list('string', ['dhl', 'ups'], ['Dhl', 'Ups']),
        'sort' => $list('string', ['-created_at', 'created_at'], ['CreatedAtDesc', 'CreatedAt']),
        'states' => ['type' => 'array', 'items' => $list('string', ['draft', 'sent'], ['Draft', 'Sent'])],
        'loose' => ['anyOf' => [[], ['type' => 'null']]],
        'mixed' => ['anyOf' => [['type' => 'string'], []]],
        'X-Mode' => $list('string', ['live', 'test'], ['Live', 'Test']),
        'size' => $list('integer', [10, 20]),
    ])->and($operation['requestBody']['content']['application/json']['schema']['properties'])->toEqual([
        'state' => $list('string', ['draft', 'sent'], ['Draft', 'Sent']),
    ]);
});

it('publishes the values of a property, beside its null and in each item of a list', function () use ($document, $list): void {
    expect($document()['components']['schemas']['ShipmentData']['properties'])->toEqual([
        'state' => $list('string', ['draft', 'in-transit'], ['Draft', 'InTransit']),
        'priority' => ['anyOf' => [$list('integer', [1, 2]), ['type' => 'null']]],
        'labels' => ['type' => 'array', 'items' => $list('string', ['fragile', 'cold'], ['Fragile', 'Cold'])],
        'answers' => ['type' => 'object', 'additionalProperties' => $list('string', ['yes', 'no'], ['Yes', 'No'])],
        'anything' => [],
        'nothing' => ['anyOf' => [[], ['type' => 'null']]],
    ]);
});

it('names no value where the document asks for no names', function () use ($document): void {
    expect(json_encode($document('none')))->not->toContain('x-enum-varnames')->not->toContain('x-enumNames')->toContain('in-transit');
});

it('keeps the null and the list the rules found, and says where the values fall short of them', function (array $standing, array $published, array $codes): void {
    $schema = ['type' => 'object', 'properties' => ['state' => $standing]];
    [$schema, , $diagnostics] = (new DeclaredBodyFields(new TypeStringParser))->apply($schema, [new BodyParameter('state', enum: [1, 2])], schemaConverter());

    expect($schema['properties']['state'])->toEqual($published)
        ->and(array_column($diagnostics, 'code'))->toBe($codes);
})->with([
    'a type and no values' => [['type' => ['integer', 'null'], 'description' => 'D'], ['anyOf' => [['type' => 'integer', 'enum' => [1, 2]], ['type' => 'null']], 'description' => 'D'], []],
    'the same values' => [['type' => 'integer', 'enum' => [2, 1]], ['type' => 'integer', 'enum' => [1, 2]], []],
    'fewer values' => [['type' => 'integer', 'enum' => [1]], ['type' => 'integer', 'enum' => [1, 2]], []],
    'more values' => [['type' => 'integer', 'enum' => [1, 2, 3]], ['type' => 'integer', 'enum' => [1, 2]], ['attribute.body-parameter-narrower']],
    'more values in a list' => [['type' => 'array', 'items' => ['type' => 'integer', 'enum' => [1, 3]]], ['type' => 'array', 'items' => ['type' => 'integer', 'enum' => [1, 2]]], ['attribute.body-parameter-narrower']],
]);

it('publishes the values a custom filter class states', function (): void {
    app()->instance(TypeEngine::class, WorkbenchEngine::make(traceOverrides: [
        ShipmentController::class.'::index' => TraceScript::forMethod(
            (string) (new ReflectionClass(ShipmentController::class))->getFileName(),
            ShipmentController::class,
            'index',
            receiverFqcn: 'Spatie\\QueryBuilder\\QueryBuilder',
        ),
    ]));
    app('router')->get('api/shipments', [ShipmentController::class, 'index']);
    $operation = stripDocuccinoRecursive(generateDocument()->document->toArray()['paths']['/api/shipments']['get']);

    expect(paramsByName($operation)['filter[weight]']['schema'])->toBe(['type' => 'string', 'enum' => ['light', 'heavy'], 'x-enum-varnames' => ['Light', 'Heavy'], 'x-enumNames' => ['Light', 'Heavy']]);
});

it('is a fact an adapter in any language can send', function (): void {
    $sent = [
        'fact' => 'parameter', 'affects' => 'query', 'producer' => 'attribute', 'layer' => 'attribute', 'name' => 'sort',
        'type' => ['kind' => 'scalar', 'scalar' => 'string'],
        'constraints' => [['is' => 'oneOf', 'values' => ['-total', 'total'], 'closed' => true, 'names' => ['TotalDesc', 'Total']]],
    ];
    $fact = new ParameterFact('query', 'sort', ['type' => 'string', 'enum' => ['-total', 'total'], 'x-enum-varnames' => ['TotalDesc', 'Total'], 'x-enumNames' => ['TotalDesc', 'Total']], null, Contribution::attribute());

    expect($fact->toArray())->toEqual($sent)
        ->and(ParameterFactReader::read($sent, '', new ValueReader))->toEqual($fact);
});

it('puts the values on the items where the parameter is a list', function () use ($list): void {
    app()->instance(TypeEngine::class, WorkbenchEngine::make(traceOverrides: [
        ShipmentController::class.'::sorted' => TraceScript::forMethod((string) (new ReflectionClass(ShipmentController::class))->getFileName(), ShipmentController::class, 'sorted', receiverFqcn: 'Spatie\\QueryBuilder\\QueryBuilder'),
    ]));
    app('router')->get('api/shipments', [ShipmentController::class, 'sorted']);
    $parameters = paramsByName(stripDocuccinoRecursive(generateDocument()->document->toArray()['paths']['/api/shipments']['get']));

    expect($parameters['sort'])->toMatchArray(['explode' => false, 'schema' => ['type' => 'array', 'items' => $list('string', ['name', '-name'], ['Name', 'NameDesc'])]])
        ->and($parameters['include'])->toMatchArray(['explode' => false, 'schema' => ['type' => 'array', 'items' => $list('string', ['parts'], ['Parts'])]]);
});

it('says where an array does not show what its values are', function () use ($document): void {
    $document();
    $reported = diagnosticsCoded(generateDocument()->diagnostics, 'attribute.enum-unusable');

    expect(array_column($reported, 'message'))->toBe(array_map(static fn (string $where): string => 'The list of values on '.$where.' is for an array or an object that does not say what it holds, so it was not documented.', [ShipmentData::class.'::$anything', ShipmentData::class.'::$nothing', 'query parameter `loose`', 'query parameter `mixed`']));
});

it('keeps the body field of an array rule, and says so', function (): void {
    $schema = ['type' => 'object', 'properties' => ['tags' => ['type' => ['array', 'object']]]];
    [$published, , $diagnostics] = (new DeclaredBodyFields(new TypeStringParser))->apply($schema, [new BodyParameter('tags', enum: ['a'])], schemaConverter());

    expect($published)->toBe($schema)->and(array_column($diagnostics, 'code'))->toBe(['attribute.enum-unusable']);
});

it('says so of a body field too, whatever stands beside the array', function (string $type): void {
    $schema = [];
    [$published, , $diagnostics] = (new DeclaredBodyFields(new TypeStringParser))->apply($schema, [new BodyParameter('tags', type: $type, enum: ['a'])], schemaConverter());

    expect(json_encode($published))->not->toContain('enum')->and(array_column($diagnostics, 'code'))->toBe(['attribute.enum-unusable']);
})->with(['array', '?array', '?iterable', 'array|string']);

it('builds the same document from its facts', function () use ($document): void {
    $document();
    [$json, $direct] = BundledBuild::collect();

    expect($direct[0])->toContain('in-transit')->and(BundledBuild::from($json))->toBe($direct)->and(BundledBuild::compiled($json))->toBe($direct);
});

it('answers from the cache as from nothing, and keys it by the files the lists are in', function () use ($document): void {
    $cached = fragmentCacheDir('closed-lists');
    $cold = $document();
    $fragment = null;
    foreach (glob($cached.'/*.json') ?: [] as $file) {
        $stored = json_decode((string) file_get_contents($file), true);
        $files = array_map(basename(...), array_column($stored['dependencies'], 'file'));
        $fragment = in_array('ShipmentController.php', $files, true) ? $files : $fragment;
    }

    expect($fragment)->toContain('ShipmentController.php', 'ShipmentData.php')->and($document())->toEqual($cold)
        ->and(diagnosticsCoded(generateDocument()->diagnostics, 'attribute.enum-unusable'))->toHaveCount(4);
});

it('gives way to what a project extension states above it, whoever comes first', function (bool $isFirst): void {
    $fact = static fn (array $values, Contribution $by): ParameterFact => new ParameterFact('query', 'sort', ['type' => 'string', 'enum' => $values, 'x-enumNames' => array_map(ucfirst(...), $values)], null, $by);
    $facts = [$fact(['a', 'b'], Contribution::attribute()), $fact(['c'], Contribution::config())];
    $operation = new OperationDraft;
    foreach ($isFirst ? array_reverse($facts) : $facts as $one) {
        $operation->state($one);
    }

    expect(stripDocuccinoRecursive($operation->freeze()->toArray())['parameters'][0]['schema'])->toEqual(['type' => 'string', 'enum' => ['c'], 'x-enumNames' => ['C']]);
})->with(['the attribute first' => [false], 'the attribute last' => [true]]);
