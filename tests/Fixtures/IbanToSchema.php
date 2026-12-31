<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures;

use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\Contracts\TypeToSchema;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Schema\SchemaResult;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;

/** An application's own mapper, written as the authoring guide shows it: with no order of its own. */
#[ExtensionOrder(priority: Priorities::DEFAULT + 1)]
final class IbanToSchema implements TypeToSchema
{
    public function supports(DType $type): bool
    {
        return $type instanceof ClassT && $type->fqcn === Iban::class;
    }

    public function toSchema(DType $type, SchemaContext $context): SchemaResult
    {
        return new SchemaResult(['type' => 'string', 'pattern' => '^[A-Z]{2}'], 1.0);
    }
}
