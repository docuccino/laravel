<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Validation\Transformers;

use Docuccino\Core\Extensions\Contracts\RuleTransformer;
use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\Validation\ValidationField;
use Docuccino\Core\Extensions\Validation\ValidationRule;

/**
 * `before`, `before_or_equal`, `after`, `after_or_equal`. The bound is a runtime relationship OpenAPI can't
 * express, so it becomes a note — and, being outside the schema, it also withdraws the synthesized
 * example: nothing constant is provably on its legal side.
 *
 * How the bound is written says nothing about the field: `after:2024-01-01` takes a value with a time, and
 * `after:now` one without. So it claims no format, and leaves the one another rule stated.
 */
final class DateComparisonRuleTransformer implements RuleTransformer
{
    private const NAMES = ['before', 'before_or_equal', 'after', 'after_or_equal'];

    public function supports(ValidationRule $rule): bool
    {
        return in_array($rule->name, self::NAMES, true);
    }

    public function handledRuleNames(): array
    {
        return self::NAMES;
    }

    public function apply(ValidationRule $rule, ValidationField $field, SchemaContext $context): void
    {
        $target = $rule->parameter();
        if ($target === null || $target === '') {
            return;
        }

        if (! $field->has('type')) {
            $field->setType('string');
        }

        $note = sprintf('%s %s.', $this->phrase($rule->name), $target);
        $field->note($note);

        // The bound is a moment or another field, so no constant is provably on the legal side of it —
        // a relative target ('tomorrow') would also have to be read against the clock. No example.
        $field->proposeExample(null);
    }

    private function phrase(string $name): string
    {
        return match ($name) {
            'before' => 'Must be a date before',
            'before_or_equal' => 'Must be a date on or before',
            'after' => 'Must be a date after',
            default => 'Must be a date on or after',
        };
    }
}
