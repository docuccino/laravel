<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Support;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ParameterDraft;
use Docuccino\Core\Draft\SchemaDraft;
use Docuccino\Core\Extensions\Context\OperationContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Patch\Remove;

/**
 * Holds a page size's literal fallback ({@see PaginatorPageParameter::size()}) to the bounds its parameter
 * finally publishes. The size producers write their `default` in the parameters phase, and the request's
 * validation rules merge their bounds onto the same key a phase later, so `integer('per_page', 50)` under
 * `max:20` would publish a default its own schema rejects. The server still serves the fallback when the
 * key is absent, so the value is never clamped: it leaves the schema and is stated beneath the
 * description instead.
 *
 * A producer that states a fact says so there, which leaves it on the parameter
 * ({@see ParameterDraft::uncheckedDefaults()}), and any other records the fallback here ({@see record()}), since
 * this pass runs at `Finalize`, once every producer of a bound has written it.
 */
final class PageSizeDefaultExtension implements OperationExtension
{
    private const string CHANNEL = 'page-size.default';

    /** Outranks the producers' own integration-layer write of the default, and nothing above that layer. */
    private const int SPECIFICITY = 1;

    public static function record(OperationContext $context, RequestPageSizeKey $size): void
    {
        if ($size->default !== null) {
            $context->notes()->record(self::CHANNEL, $size->key, (string) $size->default);
        }
    }

    public function phase(): OperationPhase
    {
        return OperationPhase::Finalize;
    }

    public function handle(OperationDraft $operation, OperationContext $context): void
    {
        foreach ($operation->parameterKeys() as $key) {
            [$in, $name] = explode(':', $key, 2);
            $parameter = $operation->parameter($in, $name);
            $defaults = $in === 'query' ? self::fallbacks($parameter, $context) : [];
            if (count($defaults) !== 1) {
                continue;
            }

            $default = (int) $defaults[0];
            $schema = $parameter->schema();

            // A default some higher layer wrote is that author's to keep, so only the producers' own is read.
            if ($schema->resolvedField('default') !== $default || self::allows($schema, $default)) {
                continue;
            }

            $by = Contribution::integration('page-size', $context->actionSource(), specificity: self::SPECIFICITY);
            $schema->set('default', Remove::value(), $by);
            if ($schema->producerFor('default') === $by->producer) {
                $parameter->declareDescriptionNote(sprintf('Defaults to `%d`.', $default), $by);
            }
        }
    }

    /**
     * Every fallback the producers gave the parameter.
     *
     * @return list<string>
     */
    private static function fallbacks(ParameterDraft $parameter, OperationContext $context): array
    {
        $recorded = $context->notes()->all()[self::CHANNEL][$parameter->name] ?? [];

        return array_values(array_unique([...$recorded, ...array_map(strval(...), $parameter->uncheckedDefaults())]));
    }

    /** Whether the bounds and value list the schema finally carries admit the default. */
    private static function allows(SchemaDraft $schema, int $default): bool
    {
        $minimum = $schema->resolvedField('minimum');
        $maximum = $schema->resolvedField('maximum');
        $exclusiveMinimum = $schema->resolvedField('exclusiveMinimum');
        $exclusiveMaximum = $schema->resolvedField('exclusiveMaximum');
        $enum = $schema->resolvedField('enum');

        return ! (is_numeric($minimum) && $default < $minimum)
            && ! (is_numeric($maximum) && $default > $maximum)
            && ! (is_numeric($exclusiveMinimum) && $default <= $exclusiveMinimum)
            && ! (is_numeric($exclusiveMaximum) && $default >= $exclusiveMaximum)
            && ! (is_array($enum) && ! in_array($default, $enum, true));
    }
}
