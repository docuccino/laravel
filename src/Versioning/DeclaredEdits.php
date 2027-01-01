<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Versioning;

use Docuccino\Attributes\Versioning\AddedEnumValue;
use Docuccino\Attributes\Versioning\AddedOperation;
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

/**
 * What the attributes of a change class say, as the data the core applies. `DeclaredEditsTest` holds the list to the
 * attributes there are.
 *
 * @internal
 */
final class DeclaredEdits
{
    /** @return list<VersionEdit> */
    public static function of(AttributeSet $attributes): array
    {
        return [
            ...array_map(static fn (MadeResponseFieldRequired $made): VersionEdit => new VersionEdit(VersionEdit::RESPONSE_FIELD_MADE_REQUIRED, schema: $made->schema, field: $made->field), $attributes->all(MadeResponseFieldRequired::class)),
            ...array_map(static fn (MadeResponseFieldOptional $made): VersionEdit => new VersionEdit(VersionEdit::RESPONSE_FIELD_MADE_OPTIONAL, schema: $made->schema, field: $made->field), $attributes->all(MadeResponseFieldOptional::class)),
            ...array_map(static fn (MadeRequestFieldOptional $made): VersionEdit => new VersionEdit(VersionEdit::REQUEST_FIELD_MADE_OPTIONAL, schema: $made->schema, field: $made->field), $attributes->all(MadeRequestFieldOptional::class)),
            ...array_map(static fn (RemovedResponseField $removed): VersionEdit => new VersionEdit(VersionEdit::RESPONSE_FIELD_REMOVED, schema: $removed->schema, field: $removed->field, type: $removed->type, required: $removed->required, description: $removed->description), $attributes->all(RemovedResponseField::class)),
            ...array_map(static fn (AddedEnumValue $added): VersionEdit => new VersionEdit(VersionEdit::ENUM_VALUE_ADDED, schema: $added->enum, value: $added->value), $attributes->all(AddedEnumValue::class)),
            ...array_map(static fn (RemovedEnumValue $removed): VersionEdit => new VersionEdit(VersionEdit::ENUM_VALUE_REMOVED, schema: $removed->enum, value: $removed->value, name: $removed->name, description: $removed->description), $attributes->all(RemovedEnumValue::class)),
            ...array_map(static fn (RenamedResponseField $renamed): VersionEdit => new VersionEdit(VersionEdit::RESPONSE_FIELD_RENAMED, schema: $renamed->schema, from: $renamed->from, to: $renamed->to), $attributes->all(RenamedResponseField::class)),
            ...array_map(static fn (RenamedRequestField $renamed): VersionEdit => new VersionEdit(VersionEdit::REQUEST_FIELD_RENAMED, schema: $renamed->schema, from: $renamed->from, to: $renamed->to), $attributes->all(RenamedRequestField::class)),
            ...array_map(static fn (RenamedParameter $renamed): VersionEdit => new VersionEdit(VersionEdit::PARAMETER_RENAMED, in: $renamed->in, from: $renamed->from, to: $renamed->to), $attributes->all(RenamedParameter::class)),
            ...array_map(static fn (AddedOperation $added): VersionEdit => new VersionEdit(VersionEdit::OPERATION_ADDED, operation: $added->operation), $attributes->all(AddedOperation::class)),
        ];
    }
}
