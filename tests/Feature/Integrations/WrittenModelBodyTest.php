<?php

declare(strict_types=1);

use App\Models\DocumentParcel;
use App\Models\EncodedParcel;
use App\Models\ForwardedParcel;
use App\Models\GuestParcel;
use App\Models\InsuredParcel;
use App\Models\LinkedParcel;
use App\Models\LoadedParcel;
use App\Models\MergedParcel;
use App\Models\NumberedParcel;
use App\Models\Parcel;
use App\Models\RedactedParcel;
use App\Models\ReferredParcel;
use App\Models\SealedParcel;
use App\Models\TaggedParcel;
use App\Models\TicketedParcel;
use App\Models\TranslatedParcel;
use App\Models\YearlyParcel;
use Docuccino\Core\Contract\ContractIndex;
use Docuccino\Core\Contract\SchemaCheck;
use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Context\RouteDependencies;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ActionRef;
use Docuccino\Core\Inference\CallableRef;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\MapT;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TraceReport;
use Docuccino\Core\Inference\TraceVisitor;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;
use Docuccino\Laravel\Integrations\Eloquent\ModelSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;

/**
 * Models that write their own serialised form (`tests/fixture-app/src/app/Models/*Parcel.php`), each sent by
 * Laravel and held to the schema published for it. The scripted returns are what the real engine recovers,
 * which the last test checks.
 */
beforeEach(function (): void {
    foreach (['WritesReference', 'AddsTranslations', ...array_map(class_basename(...), writtenBodyModels())] as $class) {
        require_once fixtureSourcePath('app/Models/'.$class.'.php');
    }
});

/** @return array<string, list<DType>> `Class::method` → what its returns are typed as */
function writtenBodyReturns(): array
{
    $shape = static fn (DType ...$fields): ArrayShapeT => new ArrayShapeT(array_map(
        static fn (string $key, DType $type): ArrayShapeField => new ArrayShapeField($key, $type),
        array_keys($fields),
        $fields,
    ));
    $parcel = $shape(id: ScalarT::string(), name: ScalarT::string(), heavy: ScalarT::bool());

    return [
        Parcel::class.'::toArray' => [$parcel],
        SealedParcel::class.'::toArray' => [$parcel],
        ReferredParcel::class.'::toArray' => [$shape(reference: ScalarT::string())],
        RedactedParcel::class.'::toArray' => [$shape(id: ScalarT::string()), new MapT(ScalarT::string(), new UnknownT('mixed'))],
        LoadedParcel::class.'::attributesToArray' => [$shape(reference: ScalarT::string(), contents: ScalarT::string())],
    ];
}

function sentParcel(string $class): Model
{
    /** @var class-string<Model> $model */
    $model = 'App\\Models\\'.$class;

    $parcel = (new $model)->forceFill(['id' => 7, 'uuid' => 'c0ffee', 'label' => 'Lamp', 'grams' => 1200, 'created_at' => now(), 'updated_at' => now()]);

    return $class === 'LoadedParcel' ? $parcel->setRelation('contents', sentParcel('Parcel')) : $parcel;
}

/** @return list<class-string<Model>> */
function writtenBodyModels(): array
{
    return [Parcel::class, SealedParcel::class, ReferredParcel::class, TaggedParcel::class, MergedParcel::class, YearlyParcel::class, TicketedParcel::class, GuestParcel::class, TranslatedParcel::class, DocumentParcel::class, LoadedParcel::class, LinkedParcel::class, InsuredParcel::class, ForwardedParcel::class, RedactedParcel::class, NumberedParcel::class, EncodedParcel::class];
}

/**
 * Each model's published schema, by its short name.
 *
 * @return array<string, array<string, mixed>>
 */
function writtenBodySchemas(): array
{
    $analyses = array_map(
        static fn (array $returns): ActionAnalysis => new ActionAnalysis(returns: array_map(static fn (DType $type): ReturnSite => new ReturnSite($type, new SourceLocation('')), $returns)),
        writtenBodyReturns(),
    );
    $columns = [
        new PropertyMetadata('id', ScalarT::int()),
        new PropertyMetadata('uuid', ScalarT::string()),
        new PropertyMetadata('label', ScalarT::string()),
        new PropertyMetadata('grams', ScalarT::int()),
    ];

    $schemas = [];
    foreach (writtenBodyModels() as $model) {
        $components = new ComponentRegistry;
        $converter = new SchemaConverter(
            [new ModelSchema, ...DefaultTypeMappers::all()],
            new StubTypeEngine($analyses, [$model => new ClassMetadata($model, $columns)], callables: [
                LoadedParcel::class.'::contents' => new ActionAnalysis(returns: [new ReturnSite(new ClassT(BelongsTo::class, [new ClassT(Parcel::class)]), new SourceLocation(''))]),
            ]),
            $components,
        );
        $schema = $converter->toSchema(new ClassT($model))->schema;
        $schemas[class_basename($model)] = $components->schemas()[class_basename($model)] ?? $schema;
    }

    return $schemas;
}

it('publishes what a model writing its own body returns, and its columns only where it keeps them', function (): void {
    $string = ['type' => 'string'];
    $integer = ['type' => 'integer'];
    $object = static fn (array $properties): array => ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties)];
    $parcel = $object(['id' => $string, 'name' => $string, 'heavy' => ['type' => 'boolean']]);

    $dates = array_fill_keys(['created_at', 'updated_at'], ['type' => 'string', 'format' => 'date-time']);
    // What a model overriding nothing is documented by.
    $columns = $object(['id' => $integer, 'uuid' => $string, 'label' => $string, 'grams' => $integer, ...$dates]);

    $published = writtenBodySchemas();
    ksort($published);

    expect($published)->toBe([
        'DocumentParcel' => $columns,
        // Which body this sends depends on who encodes it.
        'EncodedParcel' => ['type' => 'object'],
        'ForwardedParcel' => $columns,
        'GuestParcel' => $columns,
        // Its parent's columns are not in the body its parent writes.
        'InsuredParcel' => ['type' => 'object'],
        // Not the key it adds: a paginator does not send it.
        'LinkedParcel' => $columns,
        // The relation goes over the attribute of its name.
        'LoadedParcel' => $object(['reference' => $string, 'contents' => ['anyOf' => [['$ref' => '#/components/schemas/Parcel'], ['type' => 'null']]]]),
        // The columns are kept, and nothing says what the key written over one holds.
        'MergedParcel' => $object(['id' => [], 'uuid' => $string, 'label' => $string, 'grams' => $integer, ...$dates]),
        // `jsonSerialize(): mixed` need not send an object at all.
        'NumberedParcel' => [],
        'Parcel' => $parcel,
        // One path was read and the other was not, so `id` need not be sent.
        'RedactedParcel' => ['type' => 'object'],
        'ReferredParcel' => $object(['reference' => $string]),
        'SealedParcel' => $parcel,
        'TaggedParcel' => $object(['id' => [], 'uuid' => $string, 'label' => $string, 'grams' => $integer, ...$dates, 'tag' => []]),
        'TicketedParcel' => $columns,
        'TranslatedParcel' => $columns,
        'YearlyParcel' => $columns,
    ]);
});

it('publishes a schema every body Laravel sends for the model keeps', function (string $path, Closure $read): void {
    Route::get('sent/{class}/model', static fn (string $class): Model => sentParcel($class));
    Route::get('sent/{class}/collection', static fn (string $class): Collection => new Collection([sentParcel($class)]));
    Route::get('sent/{class}/paginator', static fn (string $class): LengthAwarePaginator => new LengthAwarePaginator(new Collection([sentParcel($class)]), 1, 15));
    Route::get('sent/{class}/nested', static fn (string $class): array => ['parcel' => sentParcel($class)]);
    Route::get('sent/{class}/relation', static fn (string $class): Model => (new User)->setRelation('parcel', sentParcel($class)));

    $schemas = writtenBodySchemas();
    foreach ($schemas as $name => $schema) {
        $sent = $read(json_decode((string) $this->get('sent/'.$name.'/'.$path)->assertOk()->getContent(), flags: JSON_THROW_ON_ERROR));
        $check = new SchemaCheck(ContractIndex::fromArray([
            'openapi' => '3.2.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => [],
            'components' => ['schemas' => $schemas],
        ]));

        expect($check->check($sent, ['components', 'schemas', $name], $name))->toBe([], $name)
            // A property the body does not carry would validate as long as nothing required it.
            ->and(array_diff(array_keys($schema['properties'] ?? []), array_keys((array) $sent)))->toBe([], $name);
    }
})->with([
    'returned' => ['model', static fn (mixed $body): mixed => $body],
    'in a collection' => ['collection', static fn (array $body): mixed => $body[0]],
    'in a paginator' => ['paginator', static fn (object $body): mixed => $body->data[0]],
    'nested in an array' => ['nested', static fn (object $body): mixed => $body->parcel],
    'as a relation' => ['relation', static fn (object $body): mixed => $body->parcel],
]);

it('asks for a trait\'s method in the file of the class using it, the one the engine analyses it in', function (): void {
    $engine = new class implements TypeEngine
    {
        /** @var list<string> */
        public array $asked = [];

        public function analyzeAction(ActionRef $action): ActionAnalysis
        {
            $this->asked[] = basename($action->file).':'.$action->line;

            return new ActionAnalysis;
        }

        public function analyzeCallable(CallableRef $callable): ActionAnalysis
        {
            return new ActionAnalysis;
        }

        public function classMetadata(ClassRef $class): ClassMetadata
        {
            return new ClassMetadata($class->fqcn);
        }

        public function trace(ActionRef $action, TraceVisitor $visitor): TraceReport
        {
            return new TraceReport([]);
        }
    };
    // The trait's line is one of another file, and its file is what an edit to the body changes.
    $dependencies = new RouteDependencies;
    (new SchemaConverter([new ModelSchema, ...DefaultTypeMappers::all()], $engine, new ComponentRegistry, dependencies: $dependencies))->toSchema(new ClassT(ReferredParcel::class));

    expect($engine->asked)->toBe(['ReferredParcel.php:0'])
        ->and(array_map(basename(...), $dependencies->files()))->toContain('WritesReference.php');
});

it('scripts what the real engine recovers from the same models', function (): void {
    ensureFixtureAvailable(FixtureRunner::available());

    foreach (writtenBodyReturns() as $symbol => $scripted) {
        [$class, $method] = explode('::', $symbol);
        // As the build asks: the file of the class PHP finds the method in, a trait's method being its user's.
        $declaring = (new ReflectionMethod($class, $method))->getDeclaringClass()->getShortName();
        $real = ActionAnalysis::fromArray(FixtureRunner::analyze('app/Models/'.$declaring.'.php', $class, $method));

        // Laravel's own `toArray()` is keyed by string in one major and by any key in another.
        $told = static fn (DType $type): DType|string => $type instanceof MapT ? 'a map' : $type;

        expect(array_map(static fn (ReturnSite $site): DType|string => $told($site->type), $real->returns))->toEqual(array_map($told, $scripted), $symbol);
    }
})->group('fixture');
