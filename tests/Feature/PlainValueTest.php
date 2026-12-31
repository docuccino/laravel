<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\Contracts\TypeToSchema;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\ExtensionSorter;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\ReflectedTypes;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Extensions\Schema\SchemaResult;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\NullTypeEngine;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Laravel\Registry\DefaultExtensions;
use Docuccino\Laravel\Tests\Fixtures\BuildFailure\OrphanController;
use Docuccino\Laravel\Tests\Fixtures\Envelope;
use Docuccino\Laravel\Tests\Fixtures\Iban;
use Docuccino\Laravel\Tests\Fixtures\IbanToSchema;
use Docuccino\Laravel\Tests\Fixtures\Reading;
use Docuccino\Laravel\Tests\Fixtures\Transfer;
use Illuminate\Support\Stringable;
use Ramsey\Uuid\Uuid as RamseyUuid;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\UuidV7;

it('publishes an object that is a plain value on the wire as that value', function (string $class, array $expected): void {
    $converter = new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, new ComponentRegistry);

    expect($converter->toSchema(new ClassT($class))->schema)->toBe($expected);
})->with([
    'a string' => [Iban::class, ['type' => 'string']],
    'a number, or null' => [Reading::class, ['type' => ['integer', 'number', 'null']]],
    'a uuid, by the interface most helpers return' => [UuidInterface::class, ['type' => 'string', 'format' => 'uuid']],
    'a uuid' => [RamseyUuid::class, ['type' => 'string', 'format' => 'uuid']],
    'a uuid of Symfony' => [UuidV7::class, ['type' => 'string', 'format' => 'uuid']],
    'a ulid' => [Ulid::class, ['type' => 'string', 'format' => 'ulid']],
    'the string of Laravel' => [Stringable::class, ['type' => 'string']],
    // Its method may answer anything, so it is read as before.
    'one that does not say' => [Envelope::class, ['type' => 'object']],
]);

it('encodes what it says it does', function (JsonSerializable $value, string $json): void {
    expect(json_encode($value))->toBe($json);
})->with([
    'a string' => [new Iban('NL', '91'), '"NL91"'],
    'a uuid' => [RamseyUuid::fromString('3fa85f64-5717-4562-b3fc-2c963f66afa6'), '"3fa85f64-5717-4562-b3fc-2c963f66afa6"'],
    'a ulid' => [Ulid::fromString('01ARZ3NDEKTSV4RRFFQ69G5FAV'), '"01ARZ3NDEKTSV4RRFFQ69G5FAV"'],
]);

it('says nothing of a class it cannot load', function (): void {
    expect((new ReflectedTypes)->plainValue(OrphanController::class))->toBeNull();
});

it('leaves the mappers an application registers where they stood', function (array $registered, array $expected): void {
    $config = new DocumentConfig(key: 'd', info: ['title' => 'T', 'version' => '1']);
    $mappers = array_filter(DefaultExtensions::all($config), static fn (object|string $mapper): bool => is_a($mapper, TypeToSchema::class, true));
    $sorted = (new ExtensionSorter)->sort([...array_map(static fn (object|string $mapper): object => is_string($mapper) ? app($mapper) : $mapper, array_values($mappers)), ...$registered]);

    expect((new SchemaConverter($sorted, new NullTypeEngine, new ComponentRegistry))->toSchema(new ClassT(Iban::class))->schema)->toBe($expected);
})->with([
    'none' => [[], ['type' => 'string']],
    // The class mapper answers for every class, so one behind it never did.
    'one behind the class mapper' => [[new #[ExtensionOrder(priority: Priorities::DEFAULT - 1)] class implements TypeToSchema
    {
        public function supports(DType $type): bool
        {
            return $type instanceof ClassT;
        }

        public function toSchema(DType $type, SchemaContext $context): SchemaResult
        {
            return new SchemaResult(['type' => 'integer']);
        }
    }], ['type' => 'string']],
    'one ahead of the class mapper' => [[new IbanToSchema], ['type' => 'string', 'pattern' => '^[A-Z]{2}']],
]);

it('says what a class that holds one is on each side, whichever side is met first', function (bool $requestFirst): void {
    $components = new ComponentRegistry;
    $engine = new StubTypeEngine(classes: [
        Transfer::class => new ClassMetadata(Transfer::class, [new PropertyMetadata('account', new ClassT(Iban::class))]),
        Iban::class => new ClassMetadata(Iban::class, [new PropertyMetadata('country', ScalarT::string())]),
    ]);
    $published = [];
    foreach ($requestFirst ? [true, false] : [false, true] as $request) {
        $schema = (new SchemaConverter(DefaultTypeMappers::all(), $engine, $components, request: $request))->toSchema(new ClassT(Transfer::class))->schema;
        $published[$request ? 'request' : 'response'] = basename($schema['$ref']);
    }
    $account = static fn (string $side): array => $components->schemas()[$published[$side]]['properties']['account'];

    // A client sends no encoded object, and the server sends nothing else.
    expect($account('response'))->toBe(['type' => 'string'])
        ->and($account('request'))->toHaveKey('$ref')
        ->and($published['request'])->not->toBe($published['response']);
})->with(['the request' => true, 'the response' => false]);
