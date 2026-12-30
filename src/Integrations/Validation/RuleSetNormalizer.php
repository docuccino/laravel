<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Validation;

use Closure;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\Context\OperationContext;
use Docuccino\Core\Extensions\Contracts\RuleTransformer;
use Docuccino\Core\Extensions\Validation\DeclaredFields;
use Docuccino\Core\Extensions\Validation\RecoveredRequest;
use Docuccino\Core\Extensions\Validation\RuleSet;
use Docuccino\Core\Extensions\Validation\ValidationRule;
use Docuccino\Laravel\Integrations\Support\FieldPaths;
use Docuccino\Laravel\Integrations\Validation\Transformers\SizeRuleTransformer;

/**
 * Makes a recovered field map coherent before the rule chain runs — the facts only visible ACROSS
 * fields, or in the ORDER a field's rules were written ({@see gated()}), which a per-field
 * {@see RuleTransformer} cannot see. A bare `prohibited` or `missing` field and everything
 * under it is dropped, since the API refuses it outright (the conditional forms and `prohibits` stay —
 * those fields are sendable), and `required_array_keys` states each key it names `present`
 * ({@see withRequiredKeys()}). The rest is one question asked of every field: `array` is the one word
 * Laravel's vocabulary has for both containers, so what the field's CHILD keys say decides which it is.
 * A named, non-`*` child key proves an object, and the `array`/`list` word trades for `object` — a
 * `{"type": "array", "properties": …}` validates nothing. No child key at all proves nothing, and the
 * word trades for {@see UNDECIDED_RULE}: a JSON array and a JSON object both pass those rules, so the
 * document says both rather than picking one. Every recovery integration runs this alongside
 * {@see RuleOrdering}, and reports what it could not decide ({@see undecidedFields()}).
 *
 * Once that is decided, an `in` or `not_in` beside `array` is rewritten to read the elements, as Laravel
 * reads it ({@see elementChoices()}).
 *
 * Each trade is a rewrite rather than a deletion because the type-aware rules downstream READ the type: a
 * field left with no type word at all takes its size bounds as string lengths, and which container it is
 * decides that keyword ({@see SizeRuleTransformer}).
 */
final class RuleSetNormalizer
{
    /** Laravel's rule naming the keys an array value must hold, each read as `present` on that key. */
    public const REQUIRED_KEYS_RULE = 'required_array_keys';

    /** Type rules meaning "PHP array", which a named child key resolves to an object. */
    private const ARRAY_RULES = ['array', 'list'];

    /** The word the rule vocabulary lacks for what a named child key proves. */
    private const OBJECT_RULE = 'object';

    /** The word it lacks for the container nothing decided — a value that may be either. */
    public const UNDECIDED_RULE = 'array_or_object';

    /**
     * `not_in` beside `array` on a Laravel that refuses only an array whose every element is listed
     * ({@see elementChoices()}).
     */
    public const ARRAY_NOT_IN_RULE = 'array_not_in';

    /**
     * Words that settle the container on their own, so an `array` standing beside one is a restatement
     * rather than an open question. `list` is Laravel's word for sequential keys; the other two are
     * synthesised by a recovery that read the shape from a type.
     */
    private const DECIDING_RULES = ['list', 'object', 'additional_properties'];

    /**
     * The conditional exclude rules — with bare `exclude`, the rules that stop Laravel running anything
     * written after them once one fires. Per rule and presence rule: the Laravel rule true EXACTLY while
     * the field is kept, or null where none is, and the fewest parameters needed to read the condition.
     * `exclude_with` tests the other key's presence where `required_without` tests its value, and
     * `present` admits the empty value no `required_*` rule does, so neither has a form.
     *
     * @var array<string, array{required: ?string, prohibited: ?string, min: int}>
     */
    private const KEPT_WHEN = [
        'exclude_if' => ['required' => 'required_unless', 'prohibited' => 'prohibited_unless', 'min' => 2],
        'exclude_unless' => ['required' => 'required_if', 'prohibited' => 'prohibited_if', 'min' => 2],
        'exclude_with' => ['required' => null, 'prohibited' => null, 'min' => 1],
        'exclude_without' => ['required' => 'required_with_all', 'prohibited' => null, 'min' => 1],
    ];

    /** @var Closure(): bool */
    private readonly Closure $notInRefusesAny;

    /**
     * @param  callable(): bool  $notInRefusesAny  whether `not_in` refuses an array holding any listed element
     *                                             ({@see elementChoices()}), asked only where a field needs it
     */
    public function __construct(callable $notInRefusesAny)
    {
        $this->notInRefusesAny = $notInRefusesAny(...);
    }

    public function normalize(RuleSet $rules): RuleSet
    {
        // The merged reading is normalized as the fields are, so an object whose variants are given up
        // later reads exactly as it would had none been proved.
        return new RuleSet($this->fields($rules->fields), $rules->variants, $rules->variants === [] ? [] : $this->fields($rules->merged));
    }

    /**
     * @param  array<array-key, list<ValidationRule>>  $fields
     * @return array<array-key, list<ValidationRule>>
     */
    private function fields(array $fields): array
    {
        $fields = $this->withoutProhibited(self::withRequiredKeys(array_map(self::gated(...), $fields)));

        $keys = array_keys($fields);

        $out = [];
        $arrays = [];
        $lists = [];
        foreach ($fields as $field => $fieldRules) {
            $path = (string) $field;
            $out[$field] = match (true) {
                FieldPaths::hasNamedChild($path, $keys) => self::asObject($fieldRules),
                ! FieldPaths::hasAnyChild($path, $keys) => self::asUndecided($fieldRules),
                default => $fieldRules,
            };

            $names = array_map(static fn (ValidationRule $rule): string => $rule->name, $fieldRules);
            if (in_array('array', $names, true)) {
                $arrays[] = $path;
            } elseif (in_array('list', $names, true)) {
                $lists[] = $path;
            }
        }

        // After the containers are decided, so an item key this writes decides none of them.
        return $this->elementChoices($out, $arrays, $lists);
    }

    /**
     * Beside Laravel's `array` rule, `in` and `not_in` read an array value's elements rather than the value:
     * `array|in:a,b` takes `["a"]`, `["a", "b"]` and `[]`, refusing `["c"]` and an element that is itself an
     * array. So `in` moves onto the items, as `field.*` (written if no rule names it), where an item rule
     * types it. Without `array` (`list` included) it reads the value, and stands.
     *
     * `not_in` depends on the framework (`$notInRefusesAny`). Where any listed element refuses the array,
     * `list` included, it moves onto the items as `in` does. Where only an array whose every element is
     * listed is refused, it becomes {@see ARRAY_NOT_IN_RULE}, and stands beside `list`.
     *
     * @param  array<array-key, list<ValidationRule>>  $fields
     * @param  list<string>  $arrays  the fields stating `array`, as written
     * @param  list<string>  $lists  the fields stating `list` and no `array`
     * @return array<array-key, list<ValidationRule>>
     */
    private function elementChoices(array $fields, array $arrays, array $lists): array
    {
        $rewritten = [];
        $moved = [];

        foreach ($fields as $field => $rules) {
            $array = in_array((string) $field, $arrays, true);
            if (! $array && ! in_array((string) $field, $lists, true)) {
                $rewritten[$field] = $rules;

                continue;
            }

            $kept = [];
            foreach ($rules as $rule) {
                match (true) {
                    $rule->name === 'in' && $array,
                    $rule->name === 'not_in' && ($this->notInRefusesAny)() => $moved[$field.'.*'][] = $rule,
                    $rule->name === 'not_in' && $array => $kept[] = ValidationRule::of(self::ARRAY_NOT_IN_RULE, $rule->parameters, $rule->note),
                    default => $kept[] = $rule,
                };
            }

            $rewritten[$field] = $kept;
        }

        $out = [];
        foreach ($rewritten as $field => $rules) {
            $out[$field] = [...$rules, ...$moved[(string) $field] ?? []];

            $items = $field.'.*';
            if (isset($moved[$items]) && ! array_key_exists($items, $rewritten)) {
                $out[$items] = $moved[$items];
            }
        }

        return $out;
    }

    /**
     * Say out loud what the trade above could not decide: one info per field whose container the rules
     * left open, so the widening reaches the author rather than degrading quietly. Every recovery
     * integration calls this with the set it just normalized.
     *
     * Rules are not the only way to answer it. A declaration that SETTLES the field
     * ({@see DeclaredFields::decidesContainer()}) says what the container is at a layer that outranks
     * this one, so the document will not say "either" and asking for rules that would say it again is a
     * note fired where nothing can be done. A declaration that settles nothing is not one of those, and
     * standing the note down for it would leave the field wider than the rules left it with nothing said.
     *
     * Which declarations there are is {@see RecoveredRequest::declaredFields()}'s, shared with the rules
     * recoverers' own notes so none of them can drift. They are asked for only where a field is undecided.
     *
     * @param  Closure(): DeclaredFields  $declared
     * @param  bool  $body  whether the rules land in a request body rather than query parameters
     */
    public static function report(RuleSet $normalized, OperationContext $context, Closure $declared, bool $body): void
    {
        $undecided = self::undecidedFields($normalized);
        if ($undecided === []) {
            return;
        }

        $declared = $declared();

        foreach ($undecided as $field) {
            if ($declared->decidesContainer($field)) {
                continue;
            }

            $context->components()->addDiagnostic(new Diagnostic(
                severity: Severity::Info,
                code: 'validation.container-undecided',
                message: sprintf(
                    'Validation field "%s" is an array rule with no item or key rules, so a JSON array and a JSON object both satisfy it; it is documented as either.',
                    $field,
                ),
                help: self::undecidedHelp($field, $body),
                routeSignature: $context->route()->signature(),
            ));
        }
    }

    /**
     * What clears the note for one field. Rules clear it wherever they land; a declaration clears it on
     * the terms its own layer writes on ({@see DeclaredFields}), so the sentence naming one has to name
     * the layer this route's rules actually reach — a body, where a key named inside the field proves
     * the container by being written there, or query parameters, which are one parameter per name and
     * decide nothing but by their own `type:`.
     */
    private static function undecidedHelp(string $field, bool $body): string
    {
        $declaration = $body
            ? 'A #[BodyParameter] naming a key inside "%1$s", or naming it with a type of its own, answers it too — the one for a free-form map with no keys to enumerate.'
            : 'A #[QueryParameter] naming "%1$s" with a type of its own answers it too — `object` for a free-form map with no keys to enumerate.';

        return sprintf(
            'Add "%1$s.*" rules for a list, or dotted "%1$s.<key>" rules for an object, and the document states the one the endpoint means. '.$declaration,
            $field,
        );
    }

    /**
     * The fields this normalizer could not decide a container for, in rule-set order. Read off the
     * normalized set, so it names exactly the fields the trade above touched.
     *
     * @return list<string>
     */
    private static function undecidedFields(RuleSet $normalized): array
    {
        $fields = [];
        foreach ($normalized->fields as $field => $rules) {
            foreach ($rules as $rule) {
                if ($rule->name === self::UNDECIDED_RULE) {
                    $fields[] = (string) $field;
                    break;
                }
            }
        }

        return $fields;
    }

    /**
     * One field's rules as Laravel's control flow reads them: in the order written, stopping at the first
     * exclude rule that fires. Rules ahead of the first exclude rule run on every request, so they stand.
     * A bare `exclude` always fires, so nothing after it ever runs. After a conditional one, a
     * `required`/`present`/`prohibited` holds only while the field is kept: it becomes the one rule
     * saying exactly when ({@see KEPT_WHEN}), or drops out — optional and sendable, the true floor.
     * Everything else stays, describing the value on the requests that keep it.
     *
     * @param  list<ValidationRule>  $rules
     * @return list<ValidationRule>
     */
    private static function gated(array $rules): array
    {
        $out = [];
        $gates = [];
        $refused = false;

        foreach ($rules as $rule) {
            if ($rule->name === 'exclude') {
                $out[] = $rule;

                break;
            }

            if (isset(self::KEPT_WHEN[$rule->name])) {
                $out[] = $rule;
                $gates[] = $rule;

                continue;
            }

            // A rule ahead of the gate still refuses a value on the requests that exclude the field.
            $refused = $refused || ($gates === [] && ! in_array($rule->name, ['sometimes', 'nullable', 'bail'], true));

            $presence = in_array($rule->name, ['required', 'present', 'prohibited'], true) ? $rule->name : null;

            if ($gates === [] || $presence === null) {
                $out[] = $rule;

                continue;
            }

            $kept = self::whenKept($gates, $presence, $refused);
            if ($kept !== null) {
                $out[] = $kept;
            }
        }

        return $out;
    }

    /**
     * The conditional `$presence` rule true exactly while the field is kept, or null when no single rule
     * says it. Where that is `required_unless`, it also carries what an `exclude_if` does that the rule by
     * itself does not: the field is ignored on the requests that match, unless `$refused` ahead of it.
     *
     * @param  non-empty-list<ValidationRule>  $gates
     * @param  'required'|'present'|'prohibited'  $presence
     */
    private static function whenKept(array $gates, string $presence, bool $refused): ?ValidationRule
    {
        if (count($gates) !== 1) {
            return null;
        }

        $gate = $gates[0];
        $form = self::KEPT_WHEN[$gate->name] ?? null;
        $name = $form[$presence] ?? null;
        if ($form === null || $name === null || count($gate->parameters) < $form['min'] || self::matchesAbsence($gate)) {
            return null;
        }

        return ValidationRule::of($name, $gate->parameters, $refused || $name !== 'required_unless' ? null : sprintf(
            'Ignored when %s is %s.',
            $gate->parameters[0],
            implode(' or ', array_slice($gate->parameters, 1)),
        ));
    }

    /**
     * Whether a value-comparing exclude rule lists `null`. Laravel compares an ABSENT field as null in
     * some of these rules and short-circuits it in others, so on that one value the pairs disagree.
     */
    private static function matchesAbsence(ValidationRule $gate): bool
    {
        if ($gate->name !== 'exclude_if' && $gate->name !== 'exclude_unless') {
            return false;
        }

        foreach (array_slice($gate->parameters, 1) as $value) {
            if (strtolower($value) === 'null') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, list<ValidationRule>>  $fields
     * @return array<array-key, list<ValidationRule>>
     */
    private function withoutProhibited(array $fields): array
    {
        $prohibited = [];
        foreach ($fields as $field => $fieldRules) {
            foreach ($fieldRules as $rule) {
                if ($rule->name === 'prohibited' || $rule->name === 'missing') {
                    // Cast for the same reason {@see FieldPaths::hasNamedChild()} does: a purely numeric
                    // field key reaches PHP as an INT array key, and a path is read as a string.
                    $prohibited[] = (string) $field;
                    break;
                }
            }
        }

        if ($prohibited === []) {
            return $fields;
        }

        $out = [];
        foreach ($fields as $key => $fieldRules) {
            $field = (string) $key;
            foreach ($prohibited as $dropped) {
                if ($field === $dropped || str_starts_with($field, $dropped.'.')) {
                    continue 2;
                }
            }
            $out[$key] = $fieldRules;
        }

        return $out;
    }

    /**
     * `required_array_keys:a,b` on a field as what it checks: each key it names is in the value, whatever
     * that key holds — which is exactly `present` on the key's own path, and so the JSON Schema `required`
     * that publishes. Written onto the child, created if no rule names it, so the field reads as the object
     * its named keys prove. A key Laravel reads literally but a path would split (`a.b`, `*`) names no child
     * this can write, and is left unstated.
     *
     * @param  array<array-key, list<ValidationRule>>  $fields
     * @return array<array-key, list<ValidationRule>>
     */
    private static function withRequiredKeys(array $fields): array
    {
        foreach ($fields as $field => $fieldRules) {
            foreach ($fieldRules as $rule) {
                if ($rule->name !== self::REQUIRED_KEYS_RULE) {
                    continue;
                }

                foreach ($rule->parameters as $key) {
                    if ($key === '' || str_contains($key, '.') || str_contains($key, '*')) {
                        continue;
                    }

                    $child = $field.'.'.$key;
                    $present = array_filter($fields[$child] ?? [], static fn (ValidationRule $r): bool => in_array($r->name, ['present', 'required'], true));
                    if ($present === []) {
                        $fields[$child] = [...$fields[$child] ?? [], ValidationRule::of('present')];
                    }
                }
            }
        }

        return $fields;
    }

    /**
     * The same rules with each array word replaced by `object`, in place so the type still lands ahead of
     * every rule that reads it. A field stating the word twice keeps one.
     *
     * @param  list<ValidationRule>  $rules
     * @return list<ValidationRule>
     */
    private static function asObject(array $rules): array
    {
        $out = [];
        $stated = false;

        foreach ($rules as $rule) {
            if (! in_array($rule->name, self::ARRAY_RULES, true)) {
                $out[] = $rule;

                continue;
            }

            if (! $stated) {
                $out[] = ValidationRule::of(self::OBJECT_RULE);
                $stated = true;
            }
        }

        return $out;
    }

    /**
     * The same rules with a lone `array` word traded for the undecided one. A field whose rules already
     * settle the container keeps them: `list` states sequential keys, and the two synthesised words state
     * an object, so an `array` beside any of them restates rather than asks.
     *
     * @param  list<ValidationRule>  $rules
     * @return list<ValidationRule>
     */
    private static function asUndecided(array $rules): array
    {
        $names = array_map(static fn (ValidationRule $rule): string => $rule->name, $rules);

        if (! in_array('array', $names, true) || array_intersect(self::DECIDING_RULES, $names) !== []) {
            return $rules;
        }

        return array_map(
            static fn (ValidationRule $rule): ValidationRule => $rule->name === 'array'
                ? ValidationRule::of(self::UNDECIDED_RULE)
                : $rule,
            $rules,
        );
    }
}
