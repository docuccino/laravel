<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Support;

use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Support\FrameworkClasses;

/**
 * The two JSON:API query parameters both JSON:API resource families resolve —
 * `include` (compound documents) and `fields[TYPE]` (sparse fieldsets). Laravel's first-party
 * `JsonApiRequest` and `timacdonald/json-api`'s `Support\Includes`/`Support\Fields` read the same
 * parameter shapes, so each integration's parameters extension supplies its own family predicate +
 * producer and defers both the JsonResponse-unwrapping guard and the facts themselves to here.
 */
final class JsonApiParameters
{
    /** The comma each value list splits on, which no `type: string` can say: kept beneath a description written over this one. */
    private const SEPARATOR_NOTE = 'Values are separated by `,`.';

    private const FIELDS_SEPARATOR_NOTE = 'Each type\'s fields are separated by `,`.';

    /**
     * The facts of the JSON:API params when any of the action's return types (JsonResponse-unwrapped) is a
     * JSON:API resource per the given family predicate, attributed to `integration:<producer>`.
     *
     * @param  callable(DType): bool  $involvesJsonApi
     * @return list<ParameterFact>
     */
    public static function factsIf(RouteContext $context, callable $involvesJsonApi, string $producer): array
    {
        foreach ($context->analysis()->returns as $return) {
            if ($involvesJsonApi(self::unwrap($return->type))) {
                return self::facts(Contribution::integration($producer, $context->actionSource()));
            }
        }

        return [];
    }

    /**
     * What each is for comes ahead of its shape, which is the order the trail lists what they overrule in.
     *
     * @return list<ParameterFact>
     */
    public static function facts(Contribution $by): array
    {
        return [
            new ParameterFact(
                'query',
                'include',
                null,
                null,
                $by,
                'Comma-separated list of relationships to include as compound-document data.',
                paraphrased: [self::SEPARATOR_NOTE],
            ),
            new ParameterFact('query', 'include', ['type' => 'string'], false, $by),
            // Sparse fieldsets: fields[TYPE]=a,b — an object of comma-separated strings keyed by type.
            // On an endpoint that is BOTH a Spatie-QB list and a JSON:API resource, this `fields` param
            // collides with QB's allowedFields `fields`: the pipeline merges parameters by (in + name), so
            // one write shadows the other (later layer wins) with an info diagnostic — acceptable, no dedup.
            // Each side's notes still follow whichever description wins.
            new ParameterFact(
                'query',
                'fields',
                null,
                null,
                $by,
                'Sparse fieldsets per resource type (fields[TYPE]=field1,field2).',
                paraphrased: [self::FIELDS_SEPARATOR_NOTE],
            ),
            new ParameterFact('query', 'fields', ['type' => 'object', 'additionalProperties' => ['type' => 'string']], false, $by, bracketed: true),
        ];
    }

    /** Unwrap a `JsonResponse<payload>` to its payload type; other types pass through. */
    private static function unwrap(DType $type): DType
    {
        if ($type instanceof ClassT && $type->fqcn === FrameworkClasses::JSON_RESPONSE) {
            return $type->typeArgs[0] ?? $type;
        }

        return $type;
    }
}
