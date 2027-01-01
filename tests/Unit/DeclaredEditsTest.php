<?php

declare(strict_types=1);

use Docuccino\Attributes\Versioning\AddedEnumValue;
use Docuccino\Attributes\Versioning\AddedOperation;
use Docuccino\Attributes\Versioning\ApiVersionChange;
use Docuccino\Attributes\Versioning\AppliesTo;
use Docuccino\Attributes\Versioning\MadeRequestFieldOptional;
use Docuccino\Attributes\Versioning\MadeResponseFieldOptional;
use Docuccino\Attributes\Versioning\MadeResponseFieldRequired;
use Docuccino\Attributes\Versioning\RemovedEnumValue;
use Docuccino\Attributes\Versioning\RemovedResponseField;
use Docuccino\Attributes\Versioning\RenamedParameter;
use Docuccino\Attributes\Versioning\RenamedRequestField;
use Docuccino\Attributes\Versioning\RenamedResponseField;
use Docuccino\Core\Extensions\Context\AttributeSet;
use Docuccino\Core\Versioning\VersionEdit;
use Docuccino\Laravel\Versioning\DeclaredEdits;

$declared = [
    [new MadeResponseFieldRequired('S', 'f'), ['edit' => 'responseField.madeRequired', 'schema' => 'S', 'field' => 'f']],
    [new MadeResponseFieldOptional('S', 'f'), ['edit' => 'responseField.madeOptional', 'schema' => 'S', 'field' => 'f']],
    [new MadeRequestFieldOptional('S', 'f'), ['edit' => 'requestField.madeOptional', 'schema' => 'S', 'field' => 'f']],
    [new RemovedResponseField('S', 'f', 'string', true, 'd'), ['edit' => 'responseField.removed', 'schema' => 'S', 'field' => 'f', 'type' => 'string', 'required' => true, 'description' => 'd']],
    [new RemovedResponseField('S', 'f'), ['edit' => 'responseField.removed', 'schema' => 'S', 'field' => 'f']],
    [new AddedEnumValue('S', 0), ['edit' => 'enumValue.added', 'schema' => 'S', 'value' => 0]],
    [new RemovedEnumValue('S', '', 'n', 'd'), ['edit' => 'enumValue.removed', 'schema' => 'S', 'value' => '', 'name' => 'n', 'description' => 'd']],
    [new RenamedResponseField('S', 'a', 'b'), ['edit' => 'responseField.renamed', 'schema' => 'S', 'from' => 'a', 'to' => 'b']],
    [new RenamedRequestField('S', 'a', 'b'), ['edit' => 'requestField.renamed', 'schema' => 'S', 'from' => 'a', 'to' => 'b']],
    [new RenamedParameter('query', 'a', 'b'), ['edit' => 'parameter.renamed', 'in' => 'query', 'from' => 'a', 'to' => 'b']],
    [new AddedOperation('GET /a'), ['edit' => 'operation.added', 'operation' => 'GET /a']],
];

it('says as data what an attribute of a change says', function (object $attribute, array $edit): void {
    expect(array_map(static fn (VersionEdit $edit): array => $edit->toArray(), DeclaredEdits::of(new AttributeSet([$attribute]))))->toBe([$edit]);
})->with($declared);

/** An attribute nobody translates would change nothing in the document, and nobody would be told. */
it('leaves out no attribute there is', function () use ($declared): void {
    $attributes = array_map(static fn (string $file): string => 'Docuccino\\Attributes\\Versioning\\'.basename($file, '.php'), glob(dirname(__DIR__, 3).'/attributes/src/Versioning/*.php') ?: []);
    // What a change is and where it applies, which VersionChangeCollector reads.
    $edits = array_values(array_diff($attributes, [ApiVersionChange::class, AppliesTo::class]));

    expect($edits)->not->toBe([])
        ->toEqualCanonicalizing(array_values(array_unique(array_map(static fn (array $row): string => $row[0]::class, $declared))))
        ->and(array_keys(VersionEdit::KINDS))->toEqualCanonicalizing(array_values(array_unique(array_map(static fn (array $row): string => $row[1]['edit'], $declared))));
});
