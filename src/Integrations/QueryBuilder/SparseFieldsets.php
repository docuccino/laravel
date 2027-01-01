<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\QueryBuilder;

use Docuccino\Core\Extensions\Context\OperationContext;

/**
 * That a request to this route may choose columns with `fields`, handed from the pass that documents the parameter to
 * the one that documents the answer: of which model, and whether of the models below it too.
 *
 * An entry that names a table may name the model's own or a relation's, by any of the package's spellings, so it
 * counts as both.
 *
 * @internal
 */
final readonly class SparseFieldsets
{
    private const string CHANNEL = 'query-builder.sparse-fieldset';

    /** @param  ?string  $model  null where the query's model isn't known */
    private function __construct(public ?string $model, public bool $related) {}

    public static function record(OperationContext $context, QueryBuilderFacts $facts): void
    {
        $unread = $facts->partial('fields');
        if ($facts->fields === [] && ! $unread) {
            return;
        }

        $related = $unread || array_keys(QueryBuilderParameters::fieldValues($facts->fields)) !== [''];
        $context->notes()->record(self::CHANNEL, $facts->subjectModel ?? '', $related ? 'related' : 'own');
    }

    public static function recorded(OperationContext $context): ?self
    {
        foreach ($context->notes()->all()[self::CHANNEL] ?? [] as $model => $whose) {
            return new self($model === '' ? null : (string) $model, in_array('related', $whose, true));
        }

        return null;
    }
}
