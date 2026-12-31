<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Validation\Transformers;

use Docuccino\Core\Extensions\Contracts\RuleTransformer;
use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\Validation\ValidationField;
use Docuccino\Core\Extensions\Validation\ValidationRule;
use Docuccino\Laravel\Integrations\Support\DateWireFormat;

/**
 * `date_wire:<PHP date() format>,…` — the wire format a date-typed property really accepts, or the formats
 * it accepts any of, stated outright by the recovering integration from the most specific source it has,
 * because Laravel's rule vocabulary has no word for it. Runs straight after the type rules and REPLACES
 * what they left; a bare `date` beside it runs later and adds nothing ({@see DateRuleTransformer}).
 *
 * The format is answered exactly as {@see DateFormatRuleTransformer} answers the rule where the app states
 * it outright, from the one policy in {@see DateWireFormat}: a `format` keyword only where the pattern's
 * own values satisfy it, else a string with the pattern named, and either way an example rendered WITH the
 * pattern rather than derived from the keyword. `U` is the one format that is not a string at all.
 */
final class DateWireRuleTransformer implements RuleTransformer
{
    public function supports(ValidationRule $rule): bool
    {
        return in_array($rule->name, $this->handledRuleNames(), true);
    }

    public function handledRuleNames(): array
    {
        return ['date_wire'];
    }

    public function apply(ValidationRule $rule, ValidationField $field, SchemaContext $context): void
    {
        $formats = array_values(array_filter($rule->parameters, static fn (string $format): bool => $format !== ''));
        if ($formats === []) {
            return;
        }

        if ($formats === [DateWireFormat::UNIX]) {
            $field->setType('integer');
            $field->remove('format');
            $field->replaceNotes(DateWireFormat::TIMESTAMP_NOTE);

            return;
        }

        // Several formats are tried in turn, so a value in any of them is accepted; an epoch among them
        // still takes the integer.
        $field->setTypes(in_array(DateWireFormat::UNIX, $formats, true) ? ['integer', 'string'] : ['string']);

        $oas = DateWireFormat::oasOfAll($formats);
        if ($oas !== null) {
            $field->set('format', $oas);
        } else {
            // No format names this pattern's values, so none may be claimed for the field.
            $field->remove('format');
            $field->replaceNotes(DateWireFormat::expected(...$formats));
        }

        $field->proposeExample(DateWireFormat::example($formats[0]));
    }
}
