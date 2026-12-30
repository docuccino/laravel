<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Extensions;

use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\Contracts\TypeToSchema;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Schema\SchemaResult;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Laravel\Support\FrameworkClasses;

/**
 * Converts an object a response only encodes ({@see FrameworkClasses::sentBy()}) as one nested in a body: it is
 * sent without the envelope it adds where it renders itself. Ahead of every mapper of the object, none of
 * which knows the mark.
 */
#[ExtensionOrder(priority: Priorities::FIRST + 1)]
final class EncodedPayloadTypeToSchema implements TypeToSchema
{
    public function supports(DType $type): bool
    {
        return FrameworkClasses::isEncoded($type);
    }

    public function toSchema(DType $type, SchemaContext $context): ?SchemaResult
    {
        return $type instanceof ClassT && $this->supports($type)
            ? new SchemaResult($context->convert(new ClassT($type->fqcn, array_slice($type->typeArgs, 0, -1))))
            : null;
    }
}
