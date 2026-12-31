<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Validation;

use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\RuleTransformer;
use Docuccino\Core\Extensions\Validation\RuleSet;
use Docuccino\Laravel\Integrations\Validation\Transformers\AdditionalPropertiesRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\AffixRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\AlphaRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\AnnotationRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\ArrayNotInRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\ArrayShapeRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\BooleanConstRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\ChoiceRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\ConditionalRequiredRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\ConfirmedRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\DateComparisonRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\DateFormatRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\DateRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\DateWireRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\DigitsRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\ExistsRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\FileRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\FixedPatternRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\JsonRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\NoOpRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\NoteRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\NotInRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\NumericRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\PresenceRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\ProhibitedRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\RegexRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\SizeRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\TimezoneRuleTransformer;
use Docuccino\Laravel\Integrations\Validation\Transformers\TypeRuleTransformer;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use ReflectionProperty;

/**
 * Owns the Laravel rule vocabulary and contributes it to the core chain driver as {@see RuleTransformer}
 * extensions — dogfooding the public chain exactly as a user's own rule would. Unconditional, since
 * `illuminate/validation` is in every Laravel app.
 *
 * The recovery integrations (FormRequest, inline `validate()`, Spatie Data) reuse this one chain: they only
 * produce a {@see RuleSet} and hand it to {@see RouteContext::validation()}.
 */
final class ValidationIntegration
{
    /**
     * In effect order. Registered as extension defaults, so user transformers can slot ahead of them.
     *
     * @return list<RuleTransformer>
     */
    public static function transformers(): array
    {
        return [
            new PresenceRuleTransformer(self::untrimmed()),
            new TypeRuleTransformer,
            new DateRuleTransformer,
            new AdditionalPropertiesRuleTransformer,
            new DateWireRuleTransformer,
            new DateFormatRuleTransformer,
            new DateComparisonRuleTransformer,
            new FileRuleTransformer,
            new ChoiceRuleTransformer,
            new NotInRuleTransformer,
            new ArrayNotInRuleTransformer,
            new ExistsRuleTransformer,
            new RegexRuleTransformer,
            new AlphaRuleTransformer,
            new AffixRuleTransformer,
            new DigitsRuleTransformer,
            new FixedPatternRuleTransformer,
            new JsonRuleTransformer,
            new TimezoneRuleTransformer,
            new BooleanConstRuleTransformer,
            new NumericRuleTransformer,
            new ArrayShapeRuleTransformer,
            new SizeRuleTransformer,
            new ConfirmedRuleTransformer,
            new ConditionalRequiredRuleTransformer,
            new ProhibitedRuleTransformer,
            new AnnotationRuleTransformer,
            new NoteRuleTransformer,
            new NoOpRuleTransformer,
        ];
    }

    /**
     * The keys the installed `TrimStrings` skips by default (`password` and its kin). A list an application
     * configures itself is not read, so its keys are treated as trimmed.
     *
     * @return list<string>
     */
    private static function untrimmed(): array
    {
        $except = property_exists(TrimStrings::class, 'except') ? (new ReflectionProperty(TrimStrings::class, 'except'))->getDefaultValue() : [];

        return is_array($except) ? array_values(array_filter($except, is_string(...))) : [];
    }
}
