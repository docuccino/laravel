<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\FormRequest;

use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Validation\RecoveredRequest;
use Docuccino\Core\Extensions\Validation\RuleSet;
use Docuccino\Core\Inference\ActionRef;
use Docuccino\Laravel\Integrations\Support\RuleDialect;
use Docuccino\Laravel\Integrations\Validation\CustomRuleReader;
use Docuccino\Laravel\Integrations\Validation\UnreadRule;
use ReflectionClass;

/**
 * Analyses a class's `rules()` into a {@see RuleSet} without executing it. The shared recovery tail for
 * the FormRequest and laravel-actions integrations, which differ only in how they resolve which class
 * carries the `rules()`.
 *
 * Two complementary passes: the literal path reads `rules()` as a constant array shape
 * ({@see ShapeToRuleSet}) for pipe-string and array-of-string rules; the descriptor path traces the
 * returned array with AST constant folding ({@see RulesMethodVisitor} + {@see ConstValueToRules}) to
 * recover `Rule::enum(…)`/`Rule::in(…)` factories, which the array-shape stage collapses to bare objects.
 * The descriptor path wins per field, being strictly more complete for the fields it recovers.
 *
 * A field present in the array but recovered by neither path raises a `validation.rule-unrecoverable` info
 * diagnostic, so a closure or an undocumented custom rule object never vanishes silently — worded for
 * whether the field is omitted outright or kept by another producer minus its constraints. So does one
 * documented without a rule it could not read, and one the trace gave up because a rule's content is
 * unknown, which the literal path may not then restate. A field that recovered SOME of its rules and
 * widened past values it could not read raises `validation.rule-values-unread` instead: what it publishes
 * is true, and quieter than the code.
 *
 * Neither fires for a field a declaration already publishes ({@see UnrecoveredRules}).
 */
final class RulesFromClass
{
    /**
     * @param  RuleDialect  $dialect  who validates with the `rules()`: Laravel's validator, or laravel-data,
     *                                which splits the rule strings in it differently
     */
    public function __construct(
        private readonly RuleDialect $dialect = RuleDialect::Laravel,
    ) {}

    /**
     * @param  list<string>  $documentedElsewhere  fields another producer already documents (e.g. a spatie
     *                                             Data property typed as an upload); unrecoverable rules
     *                                             for these aren't an omission, so they're diagnosed as a
     *                                             loss of constraints instead.
     */
    public function analyse(RouteContext $context, string $class, array $documentedElsewhere = []): ?RuleSet
    {
        if (! class_exists($class)) {
            return null;
        }

        $reflection = new ReflectionClass($class);

        // Record the file BEFORE the method-presence bail (design §10): adding a `rules()` to a
        // warm-cached route's FormRequest must invalidate its fragment, and the analysis-driven
        // dependency below only fires once the method exists.
        $file = $reflection->getFileName();
        if ($file !== false) {
            $context->recordDependencyFiles([$file]);
        }

        if (! $reflection->hasMethod('rules')) {
            return null;
        }

        $line = $reflection->getMethod('rules')->getStartLine();
        $ref = new ActionRef((string) $reflection->getFileName(), $class, 'rules', $line > 0 ? $line : 0);

        $customRules = new CustomRuleReader($context->explainsRule(...));
        $shapes = new ShapeToRuleSet($customRules, $this->dialect);

        // (1) Literal path — a constant array shape. Also what the deterministic stub engine scripts, so
        // the workbench golden's FormRequest body comes from here.
        $analysis = $context->engine->analyzeAction($ref);
        $context->recordDependencyFiles($analysis->dependencyFiles);
        $shapeFields = [];
        $shapeUnread = [];
        $shapeOpaque = [];
        $shapeUnrecoverable = [];
        foreach ($analysis->returns as $return) {
            $shapeFields = $shapes->convert($return->type)->fields;
            $shapeUnread = $shapes->unread();
            $shapeOpaque = $shapes->opaque();
            $shapeUnrecoverable = $shapes->unrecoverable();
            $context->recordDependencyFiles($shapes->dependencyFiles());
            break;
        }

        // (2) Descriptor path — trace the returned array with constant folding.
        $visitor = new RulesMethodVisitor(new ConstValueToRules($customRules, $this->dialect));
        $report = $context->engine->trace($ref, $visitor);
        $context->recordDependencyFiles([...$report->dependencyFiles, ...$visitor->dependencyFiles()]);
        $traceFields = $visitor->ruleSet()->fields;

        // The trace answers for every field it read; the literal path for the rest, losses included.
        $traceOpaque = $visitor->opaqueFields();
        $traced = static fn (string $field): bool => isset($traceFields[$field]) || isset($traceOpaque[$field]);
        // Replaced rather than spread, which would number a field named by digits again.
        $opaque = array_replace(array_filter($shapeOpaque, static fn (string $field): bool => ! $traced($field), ARRAY_FILTER_USE_KEY), $traceOpaque);
        $unread = array_replace(array_filter($shapeUnread, static fn (string $field): bool => ! $traced($field), ARRAY_FILTER_USE_KEY), $visitor->unreadRules());
        $unrecoverable = [...$visitor->unrecoverableFields(), ...array_filter($shapeUnrecoverable, static fn (string $field): bool => ! $traced($field))];

        $notes = new UnrecoveredRules(RecoveredRequest::declaredFields($context, $class));

        // The literal path reads the string rules of a list and skips the rest, so it would publish the
        // very rules the trace found untrue on their own. The field itself stays, with none.
        foreach ($opaque as $field => $rule) {
            $field = (string) $field;

            // Another producer documenting the field from its type answers for it instead.
            if (in_array($field, $documentedElsewhere, true)) {
                unset($shapeFields[$field], $traceFields[$field]);
                $notes->opaque($context, $field, sprintf('Validation field "%s" on %s has a rule whose content this build cannot read (%s), which can make the field optional, nullable or excluded; it is documented from its type alone, without the constraints its rules state.', $field, $class, $rule));

                continue;
            }

            if (isset($shapeFields[$field]) || ! isset($traceFields[$field])) {
                $shapeFields[$field] = [];
            }

            $notes->opaque($context, $field, sprintf('Validation field "%s" on %s has a rule whose content this build cannot read (%s), which can make the field optional, nullable or excluded; none of its rules are documented, so it is published in %s, optional and unconstrained.', $field, $class, $rule, RecoveredRequest::destination($context)));
        }

        foreach ($unread as $field => $rules) {
            $notes->unread($context, (string) $field, sprintf('Validation field "%s" on %s has a rule this build cannot read (%s), so that rule is left off %s; the rest of its rules are documented.', $field, $class, implode(', ', $rules), RecoveredRequest::destination($context)), count($rules) === 1 ? UnreadRule::classOf($rules[0]) : null);
        }

        foreach (array_values(array_unique($unrecoverable)) as $field) {
            if (isset($shapeFields[$field]) || isset($traceFields[$field]) || isset($opaque[$field])) {
                continue;
            }

            // Another producer documenting the field changes WHAT was lost — its shape survives, its
            // constraints don't — but not that something was lost, so it's reported either way.
            $notes->unrecoverable($context, $field, in_array($field, $documentedElsewhere, true)
                ? sprintf('Validation field "%s" on %s has no statically recoverable rules; it is documented from its type alone, without the constraints they state.', $field, $class)
                : sprintf('Validation field "%s" on %s has no statically recoverable rules; it is omitted from %s.', $field, $class, RecoveredRequest::destination($context)));
        }

        foreach ($visitor->widenedFields() as $field) {
            $notes->widened($context, $field, sprintf('Validation field "%s" on %s states values this build cannot read, so that constraint is left off %s; the rest of its rules are documented.', $field, $class, RecoveredRequest::destination($context)));
        }

        $merged = array_replace($shapeFields, $traceFields);

        return $merged === [] ? null : new RuleSet($merged);
    }
}
