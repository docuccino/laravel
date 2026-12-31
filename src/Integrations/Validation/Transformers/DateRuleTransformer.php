<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Validation\Transformers;

use Docuccino\Core\Extensions\Contracts\RuleTransformer;
use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\Validation\ValidationField;
use Docuccino\Core\Extensions\Validation\ValidationRule;

/**
 * `date` — anything non-relative `strtotime` parses, so a value with a time passes and reaches the action
 * whole. Neither `format: date` nor `format: date-time` is true of that, and it is said in a note. Runs after
 * the rules that state the real pattern (`date_format`, `date_wire`), and leaves what they decided.
 */
final class DateRuleTransformer implements RuleTransformer
{
    public const NOTE = 'A date, with or without a time.';

    public function supports(ValidationRule $rule): bool
    {
        return in_array($rule->name, $this->handledRuleNames(), true);
    }

    public function handledRuleNames(): array
    {
        return ['date'];
    }

    public function apply(ValidationRule $rule, ValidationField $field, SchemaContext $context): void
    {
        if ($field->types() === []) {
            $field->setType('string');
        }

        if ($field->mayClaim('format')) {
            $field->note(self::NOTE);
            $field->proposeExample('2024-01-01');
        }
    }
}
