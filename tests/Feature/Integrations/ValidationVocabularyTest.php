<?php

declare(strict_types=1);

use Docuccino\Core\Contract\ContractIndex;
use Docuccino\Core\Contract\SchemaCheck;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Draft\SchemaNotes;
use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Context\RepresentationPolicy;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\SchemaConverter;
use Docuccino\Core\Extensions\Validation\DefaultValidationRulesToSchema;
use Docuccino\Core\Extensions\Validation\RuleSet;
use Docuccino\Core\Extensions\Validation\ValidationRule;
use Docuccino\Core\Extensions\Validation\ValidationSchema;
use Docuccino\Core\Inference\NullTypeEngine;
use Docuccino\Laravel\Integrations\Support\RuleParsing;
use Docuccino\Laravel\Integrations\Validation\RuleOrdering;
use Docuccino\Laravel\Integrations\Validation\ValidationIntegration;
use Docuccino\Laravel\Tests\Fixtures\EnumDescription\UnbuildableCaseStage;
use Docuccino\Laravel\Tests\Fixtures\TypedChoices\Measure;
use Docuccino\Laravel\Tests\Fixtures\TypedChoices\Toggle;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Workbench\App\Enums\WidgetStatus;

/**
 * Exercises the Laravel rule vocabulary (the transformer set + effect-order ranking) driving the
 * core chain — the Laravel-side counterpart to the core driver's vocabulary-free unit test.
 */
function vocabularyContext(RepresentationPolicy $policy = new RepresentationPolicy): SchemaConverter
{
    return new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, new ComponentRegistry, $policy);
}

/**
 * Recover rules from `field => 'pipe|string'` shorthand, order them Laravel-style, and convert.
 *
 * @param  array<string, string>  $fields
 */
function convertLaravelRules(array $fields, RepresentationPolicy $policy = new RepresentationPolicy): ValidationSchema
{
    $set = [];
    foreach ($fields as $field => $pipe) {
        $set[$field] = RuleParsing::tokens($pipe);
    }

    $ordered = (new RuleOrdering)->order(new RuleSet($set));

    return publishedNotes((new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, vocabularyContext($policy)));
}

/**
 * Convert one field's rules built as `[name, parameters, note?]` tuples, through the same ordering +
 * core chain the real integrations use. This low-level path can express rules (enum values, exists
 * table args) that `pipe|string` shorthand cannot.
 *
 * @param  list<array{0: string, 1?: list<string>, 2?: string}>  $rules
 */
function convertFieldRules(array $rules): ValidationSchema
{
    $ruleObjects = array_map(
        static fn (array $r): ValidationRule => ValidationRule::of($r[0], $r[1] ?? [], $r[2] ?? null),
        $rules,
    );

    $ordered = (new RuleOrdering)->order(new RuleSet(['f' => $ruleObjects]));

    return publishedNotes((new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, vocabularyContext()));
}

/** The conversion with each field's notes beneath its description, as the document publishes them. */
function publishedNotes(ValidationSchema $result): ValidationSchema
{
    return new ValidationSchema(
        SchemaNotes::rendered($result->schema),
        $result->mediaType,
        $result->diagnostics,
        $result->variants,
        SchemaNotes::rendered($result->merged),
    );
}

/**
 * The floor list (docs/testing.md): every string-rule entry across every transformer gets a row here
 * asserting its schema effect. Presence/cross-field/multipart effects don't surface on the property
 * schema, so they're covered by the dedicated tests below — between them, every table entry is proven.
 *
 * Each row also pins the synthesized `example`, so this doubles as the rule → example table: a row
 * WITHOUT one is a rule that earns no example, and the reason is on the row. The two ways that happens
 * are both here — the rule pinned only a base type (`string`, `integer`), or it left the value constrained
 * outside the schema (`before`, `file`). A rule that knows the exact bytes publishes them and
 * claims a `format` only where the pattern's own values satisfy it, so no row's proposal is refused by the
 * schema its own rule wrote.
 */
/**
 * A rule that folded from an enum class publishes that enum's own vocabulary — case names and
 * `#[CaseDescription]` prose — rather than a second, plainer copy of a set the document already
 * describes elsewhere.
 */
it('names a folded enum rule from the enum cases, matched by value rather than by position', function (): void {
    // A REORDERED SUBSET on purpose: by position these values would take Draft and Published, putting
    // one case's name on another case's value in every generated client.
    $schema = convertFieldRules([['enum', ['archived', 'draft'], WidgetStatus::class]])->schema['properties']['f'];

    expect($schema['enum'])->toBe(['archived', 'draft'])
        ->and($schema['x-enum-varnames'])->toBe(['Archived', 'Draft'])
        ->and($schema['x-enumNames'])->toBe(['Archived', 'Draft'])
        // The prose is keyed by value, so a subset carries the cases it lists and a gap stays a gap —
        // and the value-keyed map is withheld while one is missing, exactly as anywhere else.
        ->and($schema['x-enum-descriptions'])->toBe(['', 'Not yet visible to applicants.'])
        ->and($schema)->not->toHaveKey('x-enumDescriptions')
        // The enum's own FQCN is the author's vocabulary: it never reaches a reader.
        ->and($schema)->not->toHaveKey('description');
});

it('reports a case description PHP cannot construct on every form a folded enum rule publishes', function (array $values, bool $components): void {
    // The rule publishes that case's prose whether it names the whole enum or only some of it, and
    // whether the set is a component or inline — so every form owes the author the one report: the
    // sentence they wrote for the case was dropped, and its docblock answers instead.
    $registry = new ComponentRegistry;
    $context = new SchemaConverter(DefaultTypeMappers::all(), new NullTypeEngine, $registry, new RepresentationPolicy(enumComponents: $components));
    $ordered = (new RuleOrdering)->order(new RuleSet(['f' => [ValidationRule::of('enum', $values, UnbuildableCaseStage::class)]]));
    $field = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, $context)->schema['properties']['f'];

    $published = isset($field['$ref']) ? $registry->schemas()['UnbuildableCaseStage'] : $field;
    $reports = array_map(static fn (Diagnostic $d): array => [$d->code, $d->message], $registry->diagnostics());

    expect($published['x-enum-descriptions'][array_search('held', $published['enum'], true)] ?? null)->toBe('Waiting for a reviewer.')
        ->and($reports)->toBe([[
            'attribute.unreadable',
            'The #[CaseDescription] on '.UnbuildableCaseStage::class.'::Held could not be instantiated and was ignored.',
        ]]);
})->with([
    'the whole enum, as its component' => [['held', 'released', 'withdrawn'], true],
    'the whole enum, inline' => [['held', 'released', 'withdrawn'], false],
    'some of the enum, which is always inline' => [['held', 'released'], true],
]);

it('maps every schema-producing string rule to its fragment', function (array $rules, array $expected): void {
    $property = convertFieldRules($rules)->schema['properties']['f'];
    ksort($property);
    ksort($expected);

    expect($property)->toBe($expected);
})->with([
    // TypeRuleTransformer — base type + format entries.
    'string' => [[['string']], ['type' => 'string']],
    'integer' => [[['integer']], ['type' => 'integer']],
    'int' => [[['int']], ['type' => 'integer']],
    'numeric' => [[['numeric']], ['type' => 'number']],
    'boolean' => [[['boolean']], ['type' => 'boolean', 'example' => true]],
    'bool' => [[['bool']], ['type' => 'boolean', 'example' => true]],
    'array' => [[['array']], ['type' => 'array']],
    'email' => [[['email']], ['format' => 'email', 'type' => 'string', 'example' => 'user@example.com']],
    'uuid' => [[['uuid']], ['format' => 'uuid', 'type' => 'string', 'example' => '3fa85f64-5717-4562-b3fc-2c963f66afa6']],
    'ulid' => [[['ulid']], ['format' => 'ulid', 'type' => 'string', 'example' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']],
    'url' => [[['url']], ['format' => 'uri', 'type' => 'string', 'example' => 'https://example.com']],
    // Either family: no standard format names both, and `anyOf` of the two would hand a generated client
    // a union for one string. Validators ignore a format they don't know, so the document is wider, not wrong.
    'ip' => [[['ip']], ['format' => 'ip', 'type' => 'string', 'example' => '192.0.2.1']],
    // One family: JSON Schema's `ipv4` and `ipv6` are the addresses `filter_var` takes under each flag
    // (`FormatRulesGoldenTest` holds the two to Laravel value by value).
    'ipv4' => [[['ipv4']], ['format' => 'ipv4', 'type' => 'string', 'example' => '192.0.2.1']],
    'ipv6' => [[['ipv6']], ['format' => 'ipv6', 'type' => 'string', 'example' => '2001:db8::1']],
    'base64' => [[['base64']], ['contentEncoding' => 'base64', 'type' => 'string', 'example' => 'ZXhhbXBsZQ==']],

    // ChoiceRuleTransformer — string set and numeric set, plus the enum-FQCN note. A validation set is
    // a closed set the application enforces, so it carries the member names every other published value
    // set carries; a numeric set needs them most, since no target language names a member `1`.
    'in (string set)' => [[['in', ['draft', 'published']]], ['enum' => ['draft', 'published'], 'type' => 'string', 'example' => 'draft', 'x-enum-varnames' => ['Draft', 'Published'], 'x-enumNames' => ['Draft', 'Published']]],
    'in (numeric set)' => [[['in', ['1', '2', '3']]], ['enum' => [1, 2, 3], 'type' => 'integer', 'example' => 1, 'x-enum-varnames' => ['_1', '_2', '_3'], 'x-enumNames' => ['_1', '_2', '_3']]],
    // The note is the enum's FQCN. It never reaches the document: a consumer cannot see the codebase,
    // and a PHP namespace path in a description is the author's vocabulary published as the reader's.
    // Unresolvable here, so the names are minted from the values; the resolvable case is its own test.
    'enum (folded values + note)' => [[['enum', ['a', 'b'], 'App\\Enums\\Kind']], ['enum' => ['a', 'b'], 'type' => 'string', 'example' => 'a', 'x-enum-varnames' => ['A', 'B'], 'x-enumNames' => ['A', 'B']]],
    // Empty value set: the rule is consumed but contributes no enum (a bare typed field remains).
    'in (empty values)' => [[['string'], ['in', []]], ['type' => 'string']],
    // A type rule beside the list types it: Laravel compares the sent value's string with each entry, so
    // `string|in:1,2` takes "1" and refuses 1. An entry no value of the type can equal is dropped.
    'in (string type)' => [[['string'], ['in', ['1', '2']]], ['enum' => ['1', '2'], 'type' => 'string', 'example' => '1', 'x-enum-varnames' => ['_1', '_2'], 'x-enumNames' => ['_1', '_2']]],
    'in (integer type)' => [[['integer'], ['in', ['1', 'a']]], ['enum' => [1], 'type' => 'integer', 'example' => 1, 'x-enum-varnames' => ['_1'], 'x-enumNames' => ['_1']]],
    'in (number type)' => [[['numeric'], ['in', ['0.5', '2']]], ['enum' => [0.5, 2], 'type' => 'number', 'example' => 0.5, 'x-enum-varnames' => ['_05', '_2'], 'x-enumNames' => ['_05', '_2']]],
    // PHP spells true "1" and false "", so `in:1,` is both booleans and `in:0,1` is only true.
    'in (boolean type)' => [[['boolean'], ['in', ['1', '']]], ['enum' => [true, false], 'type' => 'boolean', 'example' => true, 'x-enum-varnames' => ['True', 'False'], 'x-enumNames' => ['True', 'False']]],

    // SizeRuleTransformer — type-aware min/max/between/size.
    'min (string length)' => [[['string'], ['min', ['2']]], ['minLength' => 2, 'type' => 'string', 'example' => 'example']],
    'max (string length)' => [[['string'], ['max', ['9']]], ['maxLength' => 9, 'type' => 'string', 'example' => 'example']],
    'between (numeric bounds)' => [[['integer'], ['between', ['1', '5']]], ['maximum' => 5, 'minimum' => 1, 'type' => 'integer', 'example' => 1]],
    'size (array items)' => [[['array'], ['size', ['3']]], ['maxItems' => 3, 'minItems' => 3, 'type' => 'array']],
    // The object branch: Laravel's size rules count an OBJECT's keys, so a length keyword here would be
    // a bound every validator reading the document silently ignores.
    'min (object keys)' => [[['object'], ['min', ['1']]], ['minProperties' => 1, 'type' => 'object']],
    'max (object keys)' => [[['object'], ['max', ['4']]], ['maxProperties' => 4, 'type' => 'object']],
    'between (object keys)' => [[['object'], ['between', ['1', '4']]], ['maxProperties' => 4, 'minProperties' => 1, 'type' => 'object']],
    'size (object keys)' => [[['object'], ['size', ['2']]], ['maxProperties' => 2, 'minProperties' => 2, 'type' => 'object']],
    'max (map keys)' => [[['additional_properties', ['{"type":"string"}']], ['max', ['4']]], ['additionalProperties' => ['type' => 'string'], 'maxProperties' => 4, 'type' => 'object']],
    // Float bounds on a numeric field keep their decimal value (not truncated to int).
    'min (float bound)' => [[['numeric'], ['min', ['2.5']]], ['minimum' => 2.5, 'type' => 'number', 'example' => 2.5]],
    'max (float bound)' => [[['numeric'], ['max', ['9.75']]], ['maximum' => 9.75, 'type' => 'number', 'example' => 1]],

    // DateFormatRuleTransformer — the pattern named either way, and a `format` claimed only where the
    // pattern's own values satisfy it. The example is rendered WITH the pattern, since the bytes are the
    // one thing the schema cannot carry.
    'date_format (an ISO date)' => [[['date_format', ['Y-m-d']]], ['description' => 'Expected format: Y-m-d', 'format' => 'date', 'type' => 'string', 'example' => '2024-01-01']],
    'date_format (an ISO date-time)' => [[['date_format', ['Y-m-d\TH:i:sP']]], ['description' => 'Expected format: Y-m-d\TH:i:sP', 'format' => 'date-time', 'type' => 'string', 'example' => '2024-01-01T00:00:00+00:00']],
    // No `format` word describes these, so none is claimed — `date-time` would mark the value the endpoint
    // actually accepts invalid.
    'date_format (a pattern no format names)' => [[['date_format', ['Y-m-d H:i:s']]], ['description' => 'Expected format: Y-m-d H:i:s', 'type' => 'string', 'example' => '2024-01-01 00:00:00']],
    'date_format (withdraws the date rule\'s format)' => [[['date'], ['date_format', ['d/m/Y']]], ['description' => 'Expected format: d/m/Y', 'type' => 'string', 'example' => '01/01/2024']],
    // Degradation: nothing to name, so the field is a bare string rather than a format claimed of nothing.
    'date_format (no parameter)' => [[['date_format']], ['type' => 'string']],

    // RegexRuleTransformer — delimiters stripped to a bare ECMA-262 pattern.
    // PHP's `$` without `D` also matches before a final newline, which the server therefore accepts.
    'regex' => [[['regex', ['/^[a-z]+$/']]], ['pattern' => '^[a-z]+\\n?$', 'type' => 'string', 'example' => 'example']],

    // ExistsRuleTransformer — a FK reference contributes a default string type only.
    'exists' => [[['exists', ['users', 'id']]], ['type' => 'string']],
    'unique' => [[['unique', ['users']]], ['type' => 'string']],
    // Already-typed guard: an existing integer type survives a FK-reference rule.
    'exists (preserves an existing type)' => [[['integer'], ['exists', ['users', 'id']]], ['type' => 'integer']],
    // RegexRuleTransformer already-typed guard: an explicit type is preserved alongside the pattern.
    'regex (preserves an existing type)' => [[['integer'], ['regex', ['/^\\d+$/']]], ['pattern' => '^\\d+\\n?$', 'type' => 'integer']],

    // FileRuleTransformer — binary string schema (multipart switch asserted separately).
    'file' => [[['file']], ['format' => 'binary', 'type' => 'string']],
    'image' => [[['image']], ['description' => 'An image file.', 'format' => 'binary', 'type' => 'string']],

    // AlphaRuleTransformer — `:ascii` is Laravel's ASCII class exactly. Without it the server takes any
    // script's letters, so the pattern admits every non-ASCII character too: exact over ASCII, wider past
    // it, and compiled alike with or without the `u` flag (`AlphaRulesGoldenTest` holds both claims).
    'alpha' => [[['alpha']], ['pattern' => '^(?:[a-zA-Z]|[^\\x00-\\x7F])+$', 'type' => 'string', 'example' => 'example']],
    'alpha_num' => [[['alpha_num']], ['pattern' => '^(?:[a-zA-Z0-9]|[^\\x00-\\x7F])+$', 'type' => 'string', 'example' => 'example']],
    'alpha_dash' => [[['alpha_dash']], ['pattern' => '^(?:[a-zA-Z0-9_-]|[^\\x00-\\x7F])+$', 'type' => 'string', 'example' => 'example']],
    'alpha:ascii' => [[['alpha', ['ascii']]], ['pattern' => '^[a-zA-Z]+$', 'type' => 'string', 'example' => 'example']],
    'alpha_num:ascii' => [[['alpha_num', ['ascii']]], ['pattern' => '^[a-zA-Z0-9]+$', 'type' => 'string', 'example' => 'example']],
    'alpha_dash:ascii' => [[['alpha_dash', ['ascii']]], ['pattern' => '^[a-zA-Z0-9_-]+$', 'type' => 'string', 'example' => 'example']],
    // Laravel tests the first parameter for `ascii` and nothing else, so any other word is the any-script form.
    'alpha_dash (a parameter other than ascii)' => [[['alpha_dash', ['strict']]], ['pattern' => '^(?:[a-zA-Z0-9_-]|[^\\x00-\\x7F])+$', 'type' => 'string', 'example' => 'example']],

    // AffixRuleTransformer — single value → anchored pattern (literal regex-escaped); multi → description.
    'starts_with (single → pattern)' => [[['starts_with', ['abc']]], ['pattern' => '^abc', 'type' => 'string', 'example' => 'abcexample']],
    'ends_with (single → pattern, escaped)' => [[['ends_with', ['.png']]], ['pattern' => '\\.png$', 'type' => 'string', 'example' => 'example.png']],
    'starts_with (multi → description)' => [[['starts_with', ['a', 'b']]], ['description' => 'Must start with one of: a, b.', 'type' => 'string', 'example' => 'aexample']],
    'ends_with (multi → description)' => [[['ends_with', ['x', 'y']]], ['description' => 'Must end with one of: x, y.', 'type' => 'string', 'example' => 'examplex']],

    // DigitsRuleTransformer — a digit count is a string pattern (leading zeros preserved), never an int.
    'digits' => [[['digits', ['5']]], ['pattern' => '^\\d{5}$', 'type' => 'string', 'example' => '12345']],
    'digits_between' => [[['digits_between', ['2', '5']]], ['pattern' => '^\\d{2,5}$', 'type' => 'string', 'example' => '12']],
    'max_digits' => [[['max_digits', ['4']]], ['pattern' => '^\\d{1,4}$', 'type' => 'string', 'example' => '1']],
    'min_digits' => [[['min_digits', ['2']]], ['pattern' => '^\\d{2,}$', 'type' => 'string', 'example' => '12']],

    // FixedPatternRuleTransformer — no format names these, so the pattern Laravel checks is published whole.
    'mac_address' => [[['mac_address']], ['pattern' => '^(?:[0-9a-fA-F]{2}(?::[0-9a-fA-F]{2}){5}|[0-9a-fA-F]{2}(?:-[0-9a-fA-F]{2}){5}|[0-9a-fA-F]{4}(?:\\.[0-9a-fA-F]{4}){2})$', 'type' => 'string', 'example' => '00:00:5E:00:53:01']],
    'hex_color' => [[['hex_color']], ['pattern' => '^#(?:(?:[0-9a-fA-F]{3}){1,2}|(?:[0-9a-fA-F]{4}){1,2})\\n?$', 'type' => 'string', 'example' => '#000000']],

    // JsonRuleTransformer — a string carrying a JSON document.
    'json' => [[['json']], ['contentMediaType' => 'application/json', 'type' => 'string', 'example' => '{}']],

    // TimezoneRuleTransformer — no JSON-Schema format exists; documented as a described string.
    'timezone' => [[['timezone']], ['description' => 'Must be a valid timezone identifier.', 'type' => 'string', 'example' => 'UTC']],

    // DateRuleTransformer — a value with a time passes `date`, so no format, unless another rule states the
    // pattern, in either order.
    'date' => [[['date']], ['description' => 'A date, with or without a time.', 'type' => 'string', 'example' => '2024-01-01']],
    'date beside a list' => [[['date'], ['in', ['2024-05-01', '2024-06-01']]], ['description' => 'A date, with or without a time.', 'enum' => ['2024-05-01', '2024-06-01'], 'type' => 'string', 'example' => '2024-05-01', 'x-enum-varnames' => ['_20240501', '_20240601'], 'x-enumNames' => ['_20240501', '_20240601']]],
    'date beside an ISO date_format' => [[['date'], ['date_format', ['Y-m-d']]], ['description' => 'Expected format: Y-m-d', 'format' => 'date', 'type' => 'string', 'example' => '2024-01-01']],
    'date after an ISO date_format' => [[['date_format', ['Y-m-d']], ['date']], ['description' => 'Expected format: Y-m-d', 'format' => 'date', 'type' => 'string', 'example' => '2024-01-01']],
    'date after a pattern no format names' => [[['date_format', ['d/m/Y']], ['date']], ['description' => 'Expected format: d/m/Y', 'type' => 'string', 'example' => '01/01/2024']],

    // DateComparisonRuleTransformer — the bound in words. How it is written is no format of the value.
    'before' => [[['before', ['2024-01-01']]], ['description' => 'Must be a date before 2024-01-01.', 'type' => 'string']],
    'before_or_equal' => [[['before_or_equal', ['2024-01-01']]], ['description' => 'Must be a date on or before 2024-01-01.', 'type' => 'string']],
    'after' => [[['after', ['2024-01-01']]], ['description' => 'Must be a date after 2024-01-01.', 'type' => 'string']],
    'after_or_equal (date-time target)' => [[['after_or_equal', ['2024-01-01 09:00:00']]], ['description' => 'Must be a date on or after 2024-01-01 09:00:00.', 'type' => 'string']],

    // BooleanConstRuleTransformer — accepted/declined fix a boolean const. The _if forms take any value, or
    // none, while the other field holds none of the listed values, so they state no type or const: only the
    // condition, which names every value Laravel lists after the field.
    'accepted' => [[['accepted']], ['const' => true, 'type' => 'boolean']],
    'declined' => [[['declined']], ['const' => false, 'type' => 'boolean']],
    'accepted_if' => [[['accepted_if', ['terms', 'yes']]], ['description' => 'Must be accepted when terms is yes.']],
    'declined_if' => [[['declined_if', ['spam', '1']]], ['description' => 'Must be declined when spam is 1.']],
    'accepted_if (several values)' => [[['accepted_if', ['kind', 'business', 'charity']]], ['description' => 'Must be accepted when kind is business or charity.']],
    'declined_if (several values)' => [[['declined_if', ['kind', 'business', 'charity', 'trust']]], ['description' => 'Must be declined when kind is business or charity or trust.']],
    'accepted_if beside boolean' => [[['boolean'], ['accepted_if', ['kind', 'business']]], ['description' => 'Must be accepted when kind is business.', 'example' => true, 'type' => 'boolean']],
    // Degradation: Laravel refuses to run one with no value to compare, so there is no condition to name.
    'accepted_if (no value)' => [[['accepted_if', ['kind']]], []],

    // NotInRuleTransformer — the mirror of `in`: not: {enum}. It excludes values and says nothing about the
    // rest, so it states no type of its own (the agreement test below holds that to Laravel).
    'not_in (string set)' => [[['not_in', ['draft', 'deleted']]], ['not' => ['enum' => ['draft', 'deleted']]]],
    'not_in (numeric set)' => [[['not_in', ['1', '2']]], ['not' => ['enum' => [1, 2]]]],
    'not_in beside string' => [[['string'], ['not_in', ['draft']]], ['not' => ['enum' => ['draft']], 'type' => 'string']],
    'not_in beside integer' => [[['integer'], ['not_in', ['1', '2']]], ['not' => ['enum' => [1, 2]], 'type' => 'integer']],
    // ArrayNotInRuleTransformer — `not_in` beside `array`, as the normalizer rewrites it: it refuses the
    // containers whose every element is listed, each compared by its string, so the list holds every scalar
    // spelling an entry.
    'array_not_in beside array' => [[['array'], ['array_not_in', ['1', 'a']]], ['not' => ['type' => 'array', 'items' => ['enum' => ['1', 'a', 1, true]]], 'type' => 'array']],
    'array_not_in beside object' => [[['object'], ['array_not_in', ['a']]], ['not' => ['type' => 'object', 'additionalProperties' => ['enum' => ['a']]], 'type' => 'object']],
    'array_not_in beside array_or_object' => [[['array_or_object'], ['array_not_in', ['a']]], ['not' => ['type' => ['array', 'object'], 'items' => ['enum' => ['a']], 'additionalProperties' => ['enum' => ['a']]], 'type' => ['array', 'object']]],
    // Degradation: no container to read the elements of, or no list, excludes nothing.
    'array_not_in beside no container' => [[['string'], ['array_not_in', ['a']]], ['type' => 'string']],
    'array_not_in with no list' => [[['array'], ['array_not_in']], ['type' => 'array']],

    // NumericRuleTransformer — decimal note, multipleOf, and the numeric-literal comparison bounds.
    // A JSON number drops the zero of 12.50, so a string is what always keeps the places asked for.
    'decimal (fixed)' => [[['decimal', ['2']]], ['description' => 'Must have 2 decimal places.', 'type' => ['string', 'number'], 'format' => 'decimal', 'pattern' => '^[+-]?[0-9]*\\.[0-9]{2}$', 'example' => '1.00']],
    'decimal (range)' => [[['numeric'], ['decimal', ['2', '4']]], ['description' => 'Must have between 2 and 4 decimal places.', 'type' => ['string', 'number'], 'format' => 'decimal', 'pattern' => '^[+-]?[0-9]*\\.[0-9]{2,4}$', 'example' => '1.00']],
    'decimal (up to)' => [[['decimal', ['0', '2']]], ['description' => 'Must have between 0 and 2 decimal places.', 'type' => ['string', 'number'], 'format' => 'decimal', 'pattern' => '^[+-]?(?:[0-9]+(?:\\.[0-9]{0,2})?|\\.[0-9]{1,2})$', 'example' => '1']],
    'decimal (none)' => [[['decimal', ['0']]], ['description' => 'Must have 0 decimal places.', 'type' => ['string', 'integer'], 'format' => 'decimal', 'pattern' => '^[+-]?[0-9]+\\.?$', 'example' => '1']],
    'decimal beside string' => [[['string'], ['decimal', ['0', '1']]], ['description' => 'Must have between 0 and 1 decimal places.', 'type' => 'string', 'format' => 'decimal', 'pattern' => '^[+-]?(?:[0-9]+(?:\\.[0-9]{0,1})?|\\.[0-9]{1,1})$', 'example' => '1']],
    'decimal beside string, bounded' => [[['string'], ['decimal', ['0', '1']], ['min', ['1']], ['lt', ['9']]], ['description' => 'Must have between 0 and 1 decimal places. Must be at least 1. Must be less than 9.', 'type' => 'string', 'format' => 'decimal', 'pattern' => '^[+-]?(?:[0-9]+(?:\\.[0-9]{0,1})?|\\.[0-9]{1,1})$', 'example' => '1']],
    'decimal beside integer' => [[['integer'], ['decimal', ['0']]], ['description' => 'Must have 0 decimal places.', 'type' => 'integer']],
    'decimal beside a list' => [[['decimal', ['1']], ['in', ['1.5', '2.5']]], ['description' => 'Must have 1 decimal places.', 'type' => 'string', 'enum' => ['1.5', '2.5'], 'x-enum-varnames' => ['_15', '_25'], 'x-enumNames' => ['_15', '_25']]],
    'decimal (places that cross)' => [[['decimal', ['4', '2']]], ['description' => 'Must have between 4 and 2 decimal places.', 'type' => 'number']],
    'decimal (places that are no number)' => [[['decimal', ['two']]], ['type' => 'number']],
    // Laravel bounds the value of a decimal, never its length, and no keyword bounds the value of a string.
    'decimal, bounded' => [[['decimal', ['0', '2']], ['between', ['0', '100']]], ['description' => 'Must have between 0 and 2 decimal places. Must be between 0 and 100.', 'type' => ['string', 'number'], 'format' => 'decimal', 'pattern' => '^[+-]?(?:[0-9]+(?:\\.[0-9]{0,2})?|\\.[0-9]{1,2})$', 'minimum' => 0, 'maximum' => 100, 'example' => '1']],
    'decimal, bounded past the example' => [[['decimal', ['2']], ['min', ['5']]], ['description' => 'Must have 2 decimal places. Must be at least 5.', 'type' => ['string', 'number'], 'minimum' => 5, 'format' => 'decimal', 'pattern' => '^[+-]?[0-9]*\\.[0-9]{2}$']],
    'decimal, at most' => [[['decimal', ['2']], ['max', ['5']]], ['description' => 'Must have 2 decimal places. Must be at most 5.', 'type' => ['string', 'number'], 'maximum' => 5, 'format' => 'decimal', 'pattern' => '^[+-]?[0-9]*\\.[0-9]{2}$', 'example' => '1.00']],
    'decimal, of one size' => [[['decimal', ['2']], ['size', ['5']]], ['description' => 'Must have 2 decimal places. Must be 5.', 'type' => ['string', 'number'], 'minimum' => 5, 'maximum' => 5, 'format' => 'decimal', 'pattern' => '^[+-]?[0-9]*\\.[0-9]{2}$']],
    'decimal, compared' => [[['decimal', ['2']], ['gt', ['0']], ['lte', ['9']]], ['description' => 'Must have 2 decimal places. Must be greater than 0. Must be less than or equal to 9.', 'type' => ['string', 'number'], 'exclusiveMinimum' => 0, 'maximum' => 9, 'format' => 'decimal', 'pattern' => '^[+-]?[0-9]*\\.[0-9]{2}$', 'example' => '1.00']],
    'decimal, compared both ways' => [[['decimal', ['0', '2']], ['gte', ['0']], ['lt', ['1']]], ['description' => 'Must have between 0 and 2 decimal places. Must be greater than or equal to 0. Must be less than 1.', 'type' => ['string', 'number'], 'format' => 'decimal', 'pattern' => '^[+-]?(?:[0-9]+(?:\\.[0-9]{0,2})?|\\.[0-9]{1,2})$', 'minimum' => 0, 'exclusiveMaximum' => 1]],
    'decimal, a multiple' => [[['decimal', ['2']], ['multiple_of', ['0.05']]], ['description' => 'Must have 2 decimal places. Must be a multiple of 0.05.', 'type' => ['string', 'number'], 'multipleOf' => 0.05, 'format' => 'decimal', 'pattern' => '^[+-]?[0-9]*\\.[0-9]{2}$']],
    'decimal, with a size that is no number' => [[['decimal', ['2']], ['min', ['few']]], ['description' => 'Must have 2 decimal places.', 'type' => ['string', 'number'], 'format' => 'decimal', 'pattern' => '^[+-]?[0-9]*\\.[0-9]{2}$', 'example' => '1.00']],
    'multiple_of' => [[['multiple_of', ['5']]], ['multipleOf' => 5, 'type' => 'number', 'example' => 5]],
    'multiple_of (float)' => [[['multiple_of', ['0.5']]], ['multipleOf' => 0.5, 'type' => 'number', 'example' => 1]],
    'gt (numeric literal)' => [[['gt', ['0']]], ['exclusiveMinimum' => 0, 'type' => 'number', 'example' => 1]],
    'gte (numeric literal)' => [[['gte', ['1']]], ['minimum' => 1, 'type' => 'number', 'example' => 1]],
    'lt (numeric literal)' => [[['lt', ['100']]], ['exclusiveMaximum' => 100, 'type' => 'number', 'example' => 1]],
    'lte (numeric literal)' => [[['lte', ['99']]], ['maximum' => 99, 'type' => 'number', 'example' => 1]],

    // ArrayShapeRuleTransformer — list → array; distinct speaks about the list a `*` item is in, so on a
    // named field it publishes nothing (its `*` positions are asserted on separately).
    'list' => [[['list']], ['type' => 'array']],
    'distinct (a named field, which Laravel compares only with itself)' => [[['string'], ['distinct']], ['type' => 'string']],

    // AdditionalPropertiesRuleTransformer — the words the Laravel vocabulary has none of. `object`
    // says a JSON object; `additional_properties` says the same and states the value schema, which
    // arrives as JSON; `array_or_object` says nothing decided between the two. All three replace the
    // `array` a Laravel type rule can only have said.
    'additional_properties' => [[['additional_properties', ['{"type":"string"}']]], ['additionalProperties' => ['type' => 'string'], 'type' => 'object']],
    'additional_properties (open values)' => [[['additional_properties', ['{}']]], ['additionalProperties' => [], 'type' => 'object']],
    'additional_properties (overrides the array rule beside it)' => [[['array'], ['additional_properties', ['{"type":"integer"}']]], ['additionalProperties' => ['type' => 'integer'], 'type' => 'object']],
    // Degradation: nothing to decode, or a parameter that isn't a schema, leaves the field untouched.
    'additional_properties (no parameter)' => [[['string'], ['additional_properties']], ['type' => 'string']],
    'additional_properties (unparseable parameter)' => [[['string'], ['additional_properties', ['not json']]], ['type' => 'string']],
    'object' => [[['object']], ['type' => 'object']],
    'object (replaces the array rule beside it)' => [[['array'], ['object']], ['type' => 'object']],
    'array_or_object' => [[['array_or_object']], ['type' => ['array', 'object']]],
    // The bound is owed to both containers: Laravel counts the entries of either, and each keyword is
    // inert against the type it does not belong to.
    'array_or_object (bounded)' => [[['array_or_object'], ['size', ['3']]], ['maxItems' => 3, 'maxProperties' => 3, 'minItems' => 3, 'minProperties' => 3, 'type' => ['array', 'object']]],
    // The `_confirmation` partner is asserted on separately; this row is the field's own schema.
    'array_or_object (confirmed)' => [[['array_or_object'], ['confirmed']], ['type' => ['array', 'object']]],
    // An authored example is read against BOTH words, so whichever container the author wrote reads as
    // the shape it is rather than as the text of it.
    'array_or_object (a JSON object example)' => [[['array_or_object'], ['example', ['{"a":1}']]], ['example' => ['a' => 1], 'type' => ['array', 'object']]],
    'array_or_object (a JSON array example)' => [[['array_or_object'], ['example', ['[1,2]']]], ['example' => [1, 2], 'type' => ['array', 'object']]],

    // DateWireRuleTransformer — a date-typed property's own wire format, stated by the recovering
    // integration because the rule vocabulary has no word for it. The parameter is the PHP `date()` format
    // itself, answered by the same policy as `date_format` above.
    'date_wire (an ISO date)' => [[['date_wire', ['Y-m-d']]], ['format' => 'date', 'type' => 'string', 'example' => '2024-01-01']],
    'date_wire (an ISO date-time)' => [[['date_wire', ['Y-m-d\TH:i:sP']]], ['format' => 'date-time', 'type' => 'string', 'example' => '2024-01-01T00:00:00+00:00']],
    // It IS the more specific source, so unlike every already-typed guard above it REPLACES the format
    // the coarse `date` rule guessed.
    'date_wire (overrides the date rule beside it)' => [[['date'], ['date_wire', ['Y-m-d\TH:i:sP']]], ['format' => 'date-time', 'type' => 'string', 'example' => '2024-01-01T00:00:00+00:00']],
    // A format nothing names: the pattern is stated and the coarse rule's guess withdrawn, so the example
    // is bytes the endpoint accepts rather than the ISO value a `date` claim would have produced.
    'date_wire (a bespoke format)' => [[['date'], ['date_wire', ['d/m/Y']]], ['description' => 'Expected format: d/m/Y', 'type' => 'string', 'example' => '01/01/2024']],
    // An escaped literal is a literal: `\T` writes a "T" and names no time at all.
    'date_wire (an escaped literal)' => [[['date'], ['date_wire', ['Y-m-d\T']]], ['description' => 'Expected format: Y-m-d\T', 'type' => 'string', 'example' => '2024-01-01T']],
    // The one shape that isn't a string: the coarse rule's `format` goes with the type it belonged to.
    'date_wire (timestamp)' => [[['date'], ['date_wire', ['U']]], ['description' => 'Unix timestamp (seconds).', 'type' => 'integer']],
    'date_wire (no parameter)' => [[['date'], ['date_wire']], ['description' => 'A date, with or without a time.', 'type' => 'string', 'example' => '2024-01-01']],

    // ProhibitedRuleTransformer — the conditional forms stay documented, with the condition as a note.
    // (A bare `prohibited` never reaches a field at all; RuleSetNormalizerTest covers that.)
    'prohibited (no schema effect)' => [[['string'], ['prohibited']], ['type' => 'string']],
    'prohibited_if' => [[['string'], ['prohibited_if', ['status', 'locked']]], ['description' => 'Must not be sent when status is locked.', 'type' => 'string']],
    'prohibited_if (presence form)' => [[['string'], ['prohibited_if', ['status']]], ['description' => 'Must not be sent when status is present.', 'type' => 'string']],
    'prohibited_unless' => [[['string'], ['prohibited_unless', ['role', 'admin']]], ['description' => 'Must not be sent unless role is admin.', 'type' => 'string']],
    'prohibited_unless (presence form)' => [[['string'], ['prohibited_unless', ['role']]], ['description' => 'Must not be sent unless role is present.', 'type' => 'string']],
    'prohibits' => [[['string'], ['prohibits', ['legacy_name']]], ['description' => 'Sending this field requires legacy_name to be absent.', 'type' => 'string']],
    'prohibits (no parameters)' => [[['string'], ['prohibits']], ['type' => 'string']],

    // FileRuleTransformer — dimensions has no OpenAPI keyword, so the constraint list is a note
    // (multipart switch asserted separately).
    'dimensions' => [[['dimensions', ['min_width=100', 'min_height=200']]], ['description' => 'Image dimensions: min_width=100, min_height=200.']],

    // AnnotationRuleTransformer — the keywords a #[RuleSchema] states outright. An example is coerced
    // back to the field's resolved type, having travelled as a string parameter.
    'format' => [[['string'], ['format', ['iban']]], ['format' => 'iban', 'type' => 'string']],
    'format (never overwrites a type rule\'s own)' => [[['email'], ['format', ['iban']]], ['format' => 'email', 'type' => 'string', 'example' => 'user@example.com']],
    'description' => [[['string'], ['description', ['A bank reference.']]], ['description' => 'A bank reference.', 'type' => 'string']],
    // A stated description is the author's prose and a note is what the rules enforce: the prose leads
    // and the fact stands beneath it, rather than the two fused into one sentence in rule order.
    'description (leads an earlier note)' => [[['timezone'], ['description', ['Europe only.']]], ['description' => "Europe only.\n\nMust be a valid timezone identifier.", 'type' => 'string', 'example' => 'UTC']],
    'example (string)' => [[['string'], ['example', ['GB123456']]], ['example' => 'GB123456', 'type' => 'string']],
    'example (integer)' => [[['integer'], ['example', ['42']]], ['example' => 42, 'type' => 'integer']],
    'example (number)' => [[['numeric'], ['example', ['1.25']]], ['example' => 1.25, 'type' => 'number']],
    'example (boolean)' => [[['boolean'], ['example', ['true']]], ['example' => true, 'type' => 'boolean']],
    // An author's example outranks a synthesized one — the format's sample never overwrites it.
    'example (outranks the synthesized one)' => [[['email'], ['example', ['ops@example.test']]], ['example' => 'ops@example.test', 'format' => 'email', 'type' => 'string']],

    // Degradations of the synthesis itself: bounds that cross admit no value; a floor so high the
    // sample would stop illustrating anything; a format sample the length bound then rejects. Each
    // publishes no example rather than one the endpoint's own validator would refuse.
    'no example (bounds cross)' => [[['integer'], ['min', ['10']], ['max', ['5']]], ['maximum' => 5, 'minimum' => 10, 'type' => 'integer']],
    'no example (length floor above the cap)' => [[['string'], ['min', ['100']]], ['minLength' => 100, 'type' => 'string']],
    'no example (format sample too long for the bound)' => [[['email'], ['max', ['5']]], ['format' => 'email', 'maxLength' => 5, 'type' => 'string']],
    'no example (unknown format states no sample)' => [[['string'], ['format', ['iban']]], ['format' => 'iban', 'type' => 'string']],
]);

it('normalises regex delimiters to a bare ECMA-262 pattern across delimiter styles', function (string $raw, string $expected): void {
    $property = convertFieldRules([['regex', [$raw]]])->schema['properties']['f'];

    expect($property['pattern'])->toBe($expected)
        ->and($property['type'])->toBe('string');
})->with([
    // PHP's `$` also matches before a final newline unless the regex carries `D`, and ECMA-262's `$` never
    // does, so the pattern takes that newline.
    'slash' => ['/^[a-z]+$/', '^[a-z]+\\n?$'],
    'hash delimiter' => ['#^[a-z]+$#', '^[a-z]+\\n?$'],
    // An escaped delimiter is PCRE's escaped punctuation, which is the character itself.
    'hash delimiter escaped inside' => ['#^a\#b$#', '^a#b\\n?$'],
    'tilde + a trailing modifier' => ['~^[0-9]+$~u', '^[0-9]+\\n?$'],
    'the end-only modifier' => ['/^[a-z]+$/D', '^[a-z]+$'],
    // Without `/u` PHP's class escapes are ASCII, as ECMA-262's are.
    'a class escape without /u' => ['/^INV-\\d+$/', '^INV-\\d+\\n?$'],
    // `\A` and `\z` are the start and the very end, which `^` and `$` are to ECMA-262.
    'string anchors' => ['/\\A[a-z]+\\z/', '^[a-z]+$'],
    'brace bracket-pair' => ['{^[0-9]+$}', '^[0-9]+\\n?$'],
    'paren bracket-pair' => ['(hello)', 'hello'],
    'angle bracket-pair' => ['<^x$>', '^x\\n?$'],
]);

it('publishes a Unicode-wide class escape under /u no narrower than the server', function (string $rule, string $pattern, array $accepted): void {
    $property = convertFieldRules([['regex', [substr($rule, 6)]]])->schema['properties']['f'];

    // Under `/u` `\d` and `\w` are every script's, so ASCII alone would refuse what Laravel accepts; the
    // pattern read as ECMA-262 reads it (UTF, no Unicode properties) takes every such value.
    expect($property['pattern'])->toBe($pattern);
    foreach ($accepted as $value) {
        expect(Validator::make(['f' => $value], ['f' => [$rule]])->passes())->toBeTrue()
            ->and(preg_match('/(*UTF)'.$pattern.'/D', $value))->toBe(1);
    }
})->with([
    '\\d' => ['regex:/^\\d+$/u', '^(?:[0-9]|[^\\x00-\\x7F])+\\n?$', ['42', '٣', '𝟎', "42\n"]],
    '\\w in a class' => ['regex:/^[\\w-]+$/uD', '^(?:[0-9A-Za-z_-]|[^\\x00-\\x7F])+$', ['a-b', 'é-名前']],
    // A name of any script's letters, spaces and hyphens: `\\s` takes U+0085 and U+3000 under `/u` too.
    'a letter property and \\s in a class' => ['regex:/^[\\pL\\s\\-]+$/u', '^(?:[A-Za-z\\t-\\r \\-]|[^\\x00-\\x7F])+\\n?$', ['Anne-Marie', 'Zoë Smith', 'Ωμέγα', "名前\u{3000}名前", "a\u{85}b"]],
]);

it('publishes a case-insensitive regex with every case of its letters, no narrower than the server', function (string $rule, string $pattern, array $accepted): void {
    $property = convertFieldRules([['regex', [substr($rule, 6)]]])->schema['properties']['f'];

    // Under `/i` PHP takes each letter in either case, and under `/iu` the Kelvin sign for `k` and the long s
    // for `s` too; the pattern spells those cases out, so it takes every value Laravel accepts.
    expect($property['pattern'])->toBe($pattern);
    foreach ($accepted as $value) {
        expect(Validator::make(['f' => $value], ['f' => [$rule]])->passes())->toBeTrue()
            ->and(preg_match('/(*UTF)'.$pattern.'/D', $value))->toBe(1);
    }
})->with([
    'a postcode' => ['regex:/^[A-Z]{1,2}[0-9][A-Z0-9]? ?[0-9][A-Z]{2}$/i', '^[A-Za-z]{1,2}[0-9][A-Z0-9a-z]? ?[0-9][A-Za-z]{2}\\n?$', ['SW1A 1AA', 'sw1a1aa', 'm1 1Ae', "EC1A 1BB\n"]],
    'a hex colour' => ['regex:/^#(?:[0-9a-f]{3}){1,2}$/iD', '^#(?:[0-9a-fA-F]{3}){1,2}$', ['#fff', '#FFF', '#a1B2c3']],
    'a literal' => ['regex:/^v[0-9]+$/iD', '^[vV][0-9]+$', ['v1', 'V2']],
    'the Kelvin sign and the long s under /u' => ['regex:/^[a-z]+$/iuD', "^[a-zA-Z\u{212A}\u{17F}]+$", ['abc', 'ABC', "\u{212A}\u{17F}"]],
]);

it('publishes no pattern for a regex whose body a pattern reads differently, as the server reads it', function (string $rule, string $value, string $read): void {
    // The server accepts the value — by Laravel itself — and the body, read the way an ECMA-262 validator
    // reads it (`$read`, spelled in PHP's own dialect), would refuse it.
    expect(Validator::make(['f' => $value], ['f' => [$rule]])->passes())->toBeTrue()
        ->and(preg_match($read, $value))->toBe(0);

    $context = vocabularyContext();
    $ordered = (new RuleOrdering)->order(new RuleSet(['f' => [ValidationRule::of('regex', [substr($rule, 6)])]]));
    $result = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, $context);

    expect($result->schema['properties']['f'])->toBe(['type' => 'string'])
        ->and(array_map(static fn ($d): string => $d->code, $context->components()->diagnostics()))->toBe(['validation.regex-unportable']);
})->with([
    // Counted, `\\d` under `/u` is code points to PHP and UTF-16 units to ECMA-262 without its `u`.
    'a count over \\d under /u' => ['regex:/^\\d{2}$/u', '𝟎𝟎', '/^[\\x{0}-\\x{FFFF}]{2}$/u'],
    // Under `/u` PHP's `\\s` takes U+0085; ECMA-262's does not.
    '\\s under /u' => ['regex:/^\\s$/u', "\u{85}", '/^[\\t\\n\\x0B\\f\\r \\x{A0}]$/u'],
    // An inline flag is no ECMA-262 syntax at all, so the whole document would fail to compile.
    'an inline flag' => ['regex:/^(?i)[a-z]+$/', 'ABC', '/^[a-z]+$/'],
    // Without `/u` a negated class matches one byte: `é` is two of them, and one UTF-16 unit.
    'a count over a negated class' => ['regex:/^[^\\/]{2}$/', 'é', '/^[^\\/]{2}$/u'],
    // …and two negated classes can share one character's bytes between them.
    'two negated classes without /u' => ['regex:/^[^a]+[^b]+$/', 'é', '/^[^a][^b]$/u'],
    // PHP's `.` stops only at `\\n`; ECMA-262's at `\\r`, U+2028 and U+2029 too.
    'a dot' => ['regex:/^a.b$/', "a\rb", '/^a[^\\n\\r]b$/'],
]);

it('publishes no pattern a consumer would backtrack through where the server does not', function (string $rule, string $unit): void {
    // Laravel answers a long run of `é` or `€` at once — its atoms part on `é` and all refuse `€` — but widened,
    // every one takes both, and a validator tries every way of splitting the run between them.
    $attack = str_repeat($unit, 30).'!';
    expect(Validator::make(['f' => $attack], ['f' => [$rule]])->passes())->toBeFalse()
        ->and(preg_last_error())->toBe(PREG_NO_ERROR);

    $context = vocabularyContext();
    $ordered = (new RuleOrdering)->order(new RuleSet(['f' => [ValidationRule::of('regex', [substr($rule, 6)])]]));
    $result = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, $context);

    expect($result->schema['properties']['f'])->toBe(['type' => 'string'])
        ->and(array_map(static fn ($d): string => $d->code, $context->components()->diagnostics()))->toBe(['validation.regex-unportable']);
})->with([
    'letters between spaces' => ['regex:/^(?:[\pL]+[\s]+)*[\pL]+$/u', 'é'],
    'word characters between digits' => ['regex:/^(?:\w+\d+)*\w+$/u', 'é'],
    'a repeat around one property' => ['regex:/^(?:\pL+-?)*$/u', '€'],
    'adjacent properties' => ['regex:/^\pL+\s*\pL*\s*\pL*$/u', '€'],
]);

it('publishes no pattern for a regex PHP itself cannot compile', function (string $raw): void {
    $context = vocabularyContext();
    $ordered = (new RuleOrdering)->order(new RuleSet(['f' => [ValidationRule::of('regex', [$raw])]]));
    $result = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, $context);

    // Laravel's validator throws on it, so there is no value the server accepts to describe.
    expect(@preg_match($raw, ''))->toBeFalse()
        ->and($result->schema['properties']['f'])->toBe(['type' => 'string'])
        ->and(array_map(static fn ($d): string => $d->code, $context->components()->diagnostics()))->toBe(['validation.regex-unportable']);
})->with(['too short' => ['x'], 'no closing delimiter' => ['/abc'], 'an unbalanced group' => ['/^(ab$/'], 'a count PCRE refuses' => ['/a{70000}/']]);

it('publishes no pattern for a regex whose modifier changes what matches, as the server reads it', function (string $rule, string $value): void {
    // The server accepts the value — by Laravel itself — and the modifier-less body would refuse it.
    expect(Validator::make(['f' => $value], ['f' => [$rule]])->passes())->toBeTrue()
        ->and(preg_match('/'.substr($rule, 7, (int) strrpos($rule, '/') - 7).'/', $value))->toBe(0);

    $context = vocabularyContext();
    $ordered = (new RuleOrdering)->order(new RuleSet(['f' => [ValidationRule::of('regex', [substr($rule, 6)])]]));
    $result = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, $context);
    $diagnostics = $context->components()->diagnostics();

    // So the document states no pattern — a string, which is true — and says why to the author.
    expect($result->schema['properties']['f'])->toBe(['type' => 'string'])
        ->and(array_map(static fn ($d): string => $d->code, $diagnostics))->toBe(['validation.regex-modifier']);
})->with([
    'm — anchors per line' => ['regex:/^[a-z]+$/m', "abc\n123"],
    's — a dot matches a newline' => ['regex:/^a.b$/s', "a\nb"],
    'x — whitespace is not literal' => ['regex:/^a b$/x', 'ab'],
    'with others beside it' => ['regex:/^[a-z]+$/uim', "abc\n123"],
]);

it('keeps the pattern under a modifier that never narrows it', function (string $raw): void {
    $context = vocabularyContext();
    $ordered = (new RuleOrdering)->order(new RuleSet(['f' => [ValidationRule::of('regex', [$raw])]]));
    $result = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, $context);

    expect($result->schema['properties']['f']['pattern'])->toBe(str_contains($raw, 'D') ? '^[a-z]+$' : '^[a-z]+\\n?$')
        ->and($context->components()->diagnostics())->toBe([]);
})->with(['/^[a-z]+$/u', '/^[a-z]+$/D', '/^[a-z]+$/U', '/^[a-z]+$/A', '/^[a-z]+$/']);

it('applies every presence-rule entry to the required/nullable contract', function (): void {
    // required / present mark the field required.
    expect(convertFieldRules([['string'], ['required']])->schema['required'] ?? [])->toBe(['f']);
    expect(convertFieldRules([['string'], ['present']])->schema['required'] ?? [])->toBe(['f']);

    // filled means "non-empty when present", so it doesn't require presence — the field stays optional.
    expect(convertFieldRules([['string'], ['filled']])->schema)->not->toHaveKey('required');

    // sometimes leaves the field optional (no `required` list emitted).
    expect(convertFieldRules([['string'], ['sometimes']])->schema)->not->toHaveKey('required');

    // nullable widens the type to allow null (2020-12 default policy → `[t, null]`).
    expect(convertFieldRules([['string'], ['nullable']])->schema['properties']['f']['type'])->toBe(['string', 'null']);
});

it('resolves sometimes|required as optional regardless of rule order', function (): void {
    // "required when present" is optional in the request contract, order-independent.
    expect(convertFieldRules([['string'], ['sometimes'], ['required']])->schema)->not->toHaveKey('required');
    expect(convertFieldRules([['string'], ['required'], ['sometimes']])->schema)->not->toHaveKey('required');
    // required|filled is still required (filled has no presence effect).
    expect(convertFieldRules([['string'], ['required'], ['filled']])->schema['required'] ?? [])->toBe(['f']);
});

it('documents a file size bound in KB as a description note, never a length keyword', function (): void {
    $max = convertFieldRules([['file'], ['max', ['2048']]])->schema['properties']['f'];
    expect($max)->not->toHaveKey('maxLength')
        ->and($max['format'])->toBe('binary')
        ->and($max['description'])->toBe('Maximum file size: 2048 KB.');

    $between = convertFieldRules([['file'], ['between', ['10', '2048']]])->schema['properties']['f'];
    expect($between)->not->toHaveKey('maxLength')
        ->and($between['description'])->toBe('File size must be between 10 and 2048 KB.');

    $size = convertFieldRules([['file'], ['size', ['500']]])->schema['properties']['f'];
    expect($size['description'])->toBe('File size must be exactly 500 KB.');
});

it('switches to multipart on mimes/mimetypes/extensions but adds nothing else', function (): void {
    foreach (['mimes', 'mimetypes', 'extensions'] as $rule) {
        $result = convertFieldRules([['file'], [$rule, ['pdf']]]);
        expect($result->mediaType)->toBe('multipart/form-data');
    }

    // Bare mimes (no accompanying file rule) still flips multipart, and contributes no keyword.
    $bare = convertFieldRules([['mimes', ['pdf', 'doc']]]);
    expect($bare->mediaType)->toBe('multipart/form-data')
        ->and($bare->schema['properties']['f'])->toBe([]);
});

it('flips multipart on dimensions and notes the constraints, and leaves prohibited fields optional', function (): void {
    // `dimensions` implies an uploaded image: multipart, plus a description note (no wrong keyword).
    // Alongside `image` it appends to the image note rather than clobbering it.
    $dimensions = convertFieldRules([['image'], ['dimensions', ['min_width=100', 'max_width=1000']]]);
    expect($dimensions->mediaType)->toBe('multipart/form-data')
        ->and($dimensions->schema['properties']['f']['description'])->toContain('Image dimensions: min_width=100, max_width=1000.')
        ->and($dimensions->diagnostics)->toBe([]);

    // Bare `dimensions` with no params still flips multipart but adds no note.
    $bare = convertFieldRules([['dimensions']]);
    expect($bare->mediaType)->toBe('multipart/form-data')
        ->and($bare->schema['properties']['f'])->toBe([]);

    // Presence-negations reaching the chain: consumed with no schema effect, field optional. An
    // unconditional `prohibited` is dropped from the rule set before this point (RuleSetNormalizerTest).
    foreach (['prohibited', 'prohibits'] as $rule) {
        $result = convertFieldRules([['string'], [$rule]]);
        expect($result->schema['properties']['f'])->toBe(['type' => 'string'])
            ->and($result->schema)->not->toHaveKey('required')
            ->and($result->diagnostics)->toBe([]);
    }
});

it('consumes known no-op rules without a diagnostic or schema effect', function (): void {
    foreach (['bail', 'exclude', 'exclude_if', 'exclude_unless', 'exclude_with', 'exclude_without', 'current_password'] as $rule) {
        $result = convertFieldRules([['string'], [$rule]]);
        expect($result->schema['properties']['f'])->toBe(['type' => 'string'])
            ->and($result->diagnostics)->toBe([]);
    }
});

it('describes conditional-required rules and leaves the field optional', function (array $rule, string $note): void {
    $result = convertFieldRules([['string'], $rule]);

    expect($result->schema)->not->toHaveKey('required')
        ->and($result->schema['properties']['f']['description'])->toBe($note)
        ->and($result->diagnostics)->toBe([]);
})->with([
    'required_if' => [['required_if', ['status', 'active']], 'Required when status is active.'],
    'required_unless' => [['required_unless', ['role', 'admin']], 'Required unless role is admin.'],
    'required_with' => [['required_with', ['first', 'last']], 'Required when any of first, last is present.'],
    'required_with_all' => [['required_with_all', ['first', 'last']], 'Required when first, last are all present.'],
    'required_without' => [['required_without', ['first', 'last']], 'Required when any of first, last is absent.'],
    'required_without_all' => [['required_without_all', ['first', 'last']], 'Required when first, last are all absent.'],
    // One field is not a set, so "any of" and "all of" say nothing: each reads as the one sentence it is.
    'required_with, one field' => [['required_with', ['address']], 'Required when address is present.'],
    'required_with_all, one field' => [['required_with_all', ['address']], 'Required when address is present.'],
    'required_without, one field' => [['required_without', ['address']], 'Required when address is absent.'],
    'required_without_all, one field' => [['required_without_all', ['address']], 'Required when address is absent.'],
]);

it('documents the confirmed partner and switches file rules to multipart', function (): void {
    $confirmed = convertFieldRules([['string'], ['required'], ['confirmed']]);
    expect($confirmed->schema['properties'])->toHaveKey('f_confirmation')
        ->and($confirmed->schema['properties']['f_confirmation'])->toBe(['type' => 'string'])
        ->and($confirmed->schema['required'])->toBe(['f', 'f_confirmation']);

    expect(convertFieldRules([['file']])->mediaType)->toBe('multipart/form-data')
        ->and(convertFieldRules([['image']])->mediaType)->toBe('multipart/form-data');
});

it('leaves the confirmed partner optional when the field itself is not required', function (): void {
    // A non-required `confirmed` field mirrors its type but neither field joins the required list.
    $confirmed = convertFieldRules([['string'], ['confirmed']]);

    expect($confirmed->schema['properties'])->toHaveKey('f_confirmation')
        ->and($confirmed->schema['properties']['f_confirmation'])->toBe(['type' => 'string'])
        ->and($confirmed->schema)->not->toHaveKey('required');
});

it('applies size rules type-aware and independent of author order', function (): void {
    $direct = convertLaravelRules(['name' => 'string|min:2|max:100'])->schema;
    $reordered = convertLaravelRules(['name' => 'max:100|min:2|string'])->schema;
    $int = convertLaravelRules(['age' => 'integer|between:1,120'])->schema;

    // Same keywords/values whatever the author order; key order (a cosmetic difference the
    // canonicaliser normalises at emit) can vary among equal-rank rules, so compare sorted.
    $reorderedName = $reordered['properties']['name'];
    ksort($reorderedName);

    expect($direct['properties']['name'])->toBe(['type' => 'string', 'minLength' => 2, 'maxLength' => 100, 'example' => 'example'])
        ->and($reorderedName)->toBe(['example' => 'example', 'maxLength' => 100, 'minLength' => 2, 'type' => 'string'])
        ->and($int['properties']['age'])->toBe(['type' => 'integer', 'minimum' => 1, 'maximum' => 120, 'example' => 1]);
});

/*
 * `distinct` on `tags.*` refuses a body whose `tags` repeat a value, so the repeat is the LIST's to refuse:
 * `uniqueItems` on `tags`. Each row states the server's answer, read from Laravel itself, and the document
 * must never refuse a body the server takes. Where `exact`, it refuses the body too; elsewhere the server
 * refuses more than any keyword can say, and the document is the wider, true answer.
 */
it('publishes distinct as the uniqueness of the list its items are in, never refusing what the server takes', function (array $rules, array $body, bool $accepted, bool $exact): void {
    expect(Validator::make($body, $rules)->passes())->toBe($accepted);

    $schema = json_decode((string) json_encode(convertLaravelRules($rules)->schema), flags: JSON_THROW_ON_ERROR);
    $published = (new Opis\JsonSchema\Validator)->validate(json_decode((string) json_encode($body), flags: JSON_THROW_ON_ERROR), $schema)->isValid();

    expect($published)->toBe($accepted || ! $exact);
})->with([
    'a repeated item' => [['tags.*' => 'string|distinct'], ['tags' => ['a', 'a']], false, true],
    'items that differ' => [['tags.*' => 'string|distinct'], ['tags' => ['a', 'b']], true, true],
    'a repeated enum case' => [['tags.*' => 'distinct|in:read,write'], ['tags' => ['read', 'read']], false, true],
    'a repeated boolean' => [['tags.*' => 'boolean|distinct'], ['tags' => [true, true]], false, true],
    'a repeat under strict' => [['tags.*' => 'string|distinct:strict'], ['tags' => ['a', 'a']], false, true],
    'a repeat under ignore_case' => [['tags.*' => 'string|distinct:ignore_case'], ['tags' => ['a', 'a']], false, true],
    // Stricter than any keyword: the document takes it.
    'another case under ignore_case' => [['tags.*' => 'string|distinct:ignore_case'], ['tags' => ['a', 'A']], false, false],
    // The body itself is the list.
    'a repeat in a top-level list' => [['*' => 'integer|distinct'], [1, 1], false, true],
    'a repeat inside one row of a matrix' => [['m.*.*' => 'integer|distinct'], ['m' => [[1, 1]]], false, true],
    // Laravel compares every cell, across rows too: each row is unique, and that is all a keyword says.
    'a repeat across rows of a matrix' => [['m.*.*' => 'integer|distinct'], ['m' => [[1], [1]]], false, false],
    'a repeat across lists in objects' => [['a.*.b.*' => 'integer|distinct'], ['a' => [['b' => [1]], ['b' => [1]]]], false, false],
    // Laravel skips a null on a nullable item, and never compares an array item, so neither is a repeat.
    'repeated nulls on nullable items' => [['tags.*' => 'nullable|string|distinct'], ['tags' => [null, null]], true, true],
    'repeated arrays on array items' => [['tags.*' => 'array|distinct'], ['tags' => [[1], [1]]], true, true],
    // Strict comparison tells an int from a float of the same value; JSON does not.
    'one and one point nought under strict' => [['tags.*' => 'integer|distinct:strict'], ['tags' => [1, 1.0]], true, true],
    // A named field's pattern matches only itself, so there is nothing to compare it with.
    'a repeat in a list whose own key is distinct' => [['tags' => 'array|distinct'], ['tags' => [1, 1]], true, true],
    // `lines.*.sku` compares skus across objects. Two equal objects without one repeat nothing.
    'equal objects with no value to compare' => [['lines.*.sku' => 'string|distinct'], ['lines' => [['note' => 'x'], ['note' => 'x']]], true, true],
    'a value repeated across objects' => [['lines.*.sku' => 'string|distinct'], ['lines' => [['sku' => 'a'], ['sku' => 'a']]], false, false],
]);

/*
 * A rule that only EXCLUDES values says nothing about the type of the rest: `not_in:admin` takes `5` and
 * `[1]`, and `not_in:1,2` takes `'abc'`. Each row states the server's answer, read from Laravel itself, and
 * the document must never refuse a value the server takes; where `exact`, it refuses the value too.
 */
it('publishes an exclusion-only rule no narrower than the server reads it', function (string $rules, mixed $value, bool $accepted, bool $exact): void {
    expect(Validator::make(['f' => $value, 'other' => 'taken'], ['f' => $rules])->passes())->toBe($accepted);

    $schema = json_decode((string) json_encode(convertLaravelRules(['f' => $rules])->schema['properties']['f'] ?: new stdClass), flags: JSON_THROW_ON_ERROR);
    $published = (new Opis\JsonSchema\Validator)->validate(json_decode((string) json_encode($value), flags: JSON_THROW_ON_ERROR), $schema)->isValid();

    expect($published)->toBe($accepted || ! $exact);
})->with([
    'an excluded word' => ['not_in:admin,root', 'admin', false, true],
    'another word' => ['not_in:admin,root', 'support', true, true],
    'a number beside excluded words' => ['not_in:admin,root', 5, true, true],
    'a list beside excluded words' => ['not_in:admin,root', [1], true, true],
    'a boolean beside excluded words' => ['not_in:admin,root', true, true, true],
    'an excluded number' => ['not_in:1,2', 1, false, true],
    'another number' => ['not_in:1,2', 3, true, true],
    'a word beside excluded numbers' => ['not_in:1,2', 'abc', true, true],
    // Laravel compares as strings, so it refuses the string spelling too; the document is the wider answer.
    'an excluded number, as a string' => ['not_in:1,2', '1', false, false],
    // A type rule beside it still types the field.
    'a number where string excludes words' => ['string|not_in:admin', 5, false, true],
    'a word where integer excludes numbers' => ['integer|not_in:1,2', 'abc', false, true],
    // And the list is read in that type, as Laravel compares the sent value's string with it.
    'an excluded string of a number' => ['string|not_in:1,2', '1', false, true],
    'another string of a number' => ['string|not_in:1,2', '3', true, true],
    'a number beside excluded strings of numbers' => ['string|not_in:1,2', 1, false, true],
    'an excluded boolean' => ['boolean|not_in:1', true, false, true],
    'the boolean not excluded' => ['boolean|not_in:1', false, true, true],
    // No integer equals `a`, so it excludes none.
    'an integer beside an excluded word' => ['integer|not_in:a', 1, true, true],
    // The other exclusion-only rules publish nothing, so they cannot narrow either.
    'a number where different names a field' => ['different:other', 5, true, true],
    'a number beside not_regex' => ['not_regex:/^a$/', 5, true, true],
    'a number beside doesnt_start_with' => ['doesnt_start_with:a', 5, true, true],
    'a number beside doesnt_end_with' => ['doesnt_end_with:a', 5, true, true],
    'a number beside prohibited_unless' => ['prohibited_unless:other,taken', 5, true, true],
]);

/*
 * Beside Laravel's `array` rule, `in` and `not_in` compare an array value's elements, each by its string, and
 * `in` refuses an element that is itself an array: `array|in:a,b` takes `["a"]` and `[]`. Without `array` —
 * `list` included — `in` compares the value, which no array matches. `not_in` refuses an array holding any
 * listed element, whatever stands beside it, or before Laravel 12.75 and 13.45 one beside `array` whose every
 * element is listed.
 * Each row states the server's answer, read from Laravel itself, and the document's, read through the
 * normalizer every recovery runs. They differ only where a row's comment says why.
 */
it('publishes in and not_in beside array as the elements Laravel compares', function (array $rules, mixed $value, bool $accepted, bool $published): void {
    expect(Validator::make(['f' => $value], $rules)->passes())->toBe($accepted);

    $set = [];
    foreach ($rules as $field => $pipe) {
        $set[$field] = RuleParsing::tokens($pipe);
    }
    $ordered = (new RuleOrdering)->order(ruleSetNormalizer()->normalize(new RuleSet($set)));
    $schema = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, vocabularyContext())->schema;
    $valid = (new Opis\JsonSchema\Validator)->validate(
        json_decode((string) json_encode(['f' => $value]), flags: JSON_THROW_ON_ERROR),
        json_decode((string) json_encode($schema), flags: JSON_THROW_ON_ERROR),
    )->isValid();

    expect($valid)->toBe($published);
})->with([
    'a listed element' => [['f' => 'array|in:a,b'], ['a'], true, true],
    'every element listed' => [['f' => 'array|in:a,b'], ['a', 'b'], true, true],
    'an element not listed' => [['f' => 'array|in:a,b'], ['c'], false, false],
    'one element of two not listed' => [['f' => 'array|in:a,b'], ['a', 'c'], false, false],
    'no elements' => [['f' => 'array|in:a,b'], [], true, true],
    'an element that is an array' => [['f' => 'array|in:a,b'], [['a']], false, false],
    'a listed value that is no array' => [['f' => 'array|in:a,b'], 'a', false, false],
    'null beside nullable' => [['f' => 'nullable|array|in:a,b'], null, true, true],
    // `array` takes an object too, whose values Laravel compares. `items` says nothing of them, so the
    // document is the wider answer.
    'an object whose value is listed' => [['f' => 'array|in:a,b'], ['k' => 'a'], true, true],
    'an object whose value is not listed' => [['f' => 'array|in:a,b'], ['k' => 'c'], false, true],
    // An item rule types the list, as it types `in` written on the items.
    'a listed element beside string items' => [['f' => 'array|in:1,2', 'f.*' => 'string'], ['1'], true, true],
    'a number beside string items' => [['f' => 'array|in:1,2', 'f.*' => 'string'], [1], false, false],
    'a listed element beside distinct items' => [['f' => 'array|in:a,b', 'f.*' => 'string|distinct'], ['a', 'b'], true, true],
    'a repeat beside distinct items' => [['f' => 'array|in:a,b', 'f.*' => 'string|distinct'], ['a', 'a'], false, false],
    // With nothing typing the elements, an all-integer list reads as integers, as `in` on a field does, and
    // the server's other spelling is left out of it, as a bare `integer` leaves out "3".
    'a listed integer, untyped' => [['f' => 'array|in:1,2'], [1], true, true],
    'a listed integer as a string, untyped' => [['f' => 'array|in:1,2'], ['1'], true, false],
    'a listed element of an item that is an array' => [['f.*' => 'array|in:a,b'], [['a']], true, true],
    'an outsider in an item that is an array' => [['f.*' => 'array|in:a,b'], [['c']], false, false],
    // Without `array`, `in` compares the value, and an array never matches.
    'a list beside list' => [['f' => 'list|in:a,b'], ['a'], false, false],
    'a list with no array rule' => [['f' => 'in:a,b'], ['a'], false, false],
    'every element excluded' => [['f' => 'array|not_in:a,b'], ['a'], false, false],
    'an element not excluded' => [['f' => 'array|not_in:a,b'], ['c'], true, true],
    'one element of two excluded' => [['f' => 'array|not_in:a,b'], ['a', 'c'], ! notInRefusesAnyElement(), ! notInRefusesAnyElement()],
    'no elements, beside an exclusion' => [['f' => 'array|not_in:a,b'], [], notInRefusesAnyElement(), notInRefusesAnyElement()],
    'an element that is an array, never excluded' => [['f' => 'array|not_in:a,b'], [['a']], true, true],
    // On the items, the exclusion says nothing of an object's values, as `in` does not: the wider answer.
    'an object whose value is excluded' => [['f' => 'array|not_in:a,b'], ['k' => 'a'], false, notInRefusesAnyElement()],
    'an object whose value is not excluded' => [['f' => 'array|not_in:a,b'], ['k' => 'c'], true, true],
    'null beside nullable, not excluded' => [['f' => 'nullable|array|not_in:a,b'], null, true, true],
    // Laravel compares each element's string, so it excludes a number and its string alike, and `true` as "1".
    'an excluded number' => [['f' => 'array|not_in:1,2', 'f.*' => 'integer'], [1], false, false],
    'an excluded number as a string' => [['f' => 'array|not_in:1,2'], ['1', 2], false, false],
    // Untyped items read the list as integers, as a bare `not_in` does, and leave out the server's other spelling.
    'true, excluded as 1' => [['f' => 'array|not_in:1,2'], [true], false, notInRefusesAnyElement()],
    'an excluded number beside one that is not' => [['f' => 'array|not_in:1,2', 'f.*' => 'integer'], [1, 3], ! notInRefusesAnyElement(), ! notInRefusesAnyElement()],
    'a number not excluded' => [['f' => 'array|not_in:1,2', 'f.*' => 'integer'], [3], true, true],
    'a listed element beside list' => [['f' => 'list|not_in:a,b'], ['a'], ! notInRefusesAnyElement(), ! notInRefusesAnyElement()],
    'an element not listed beside list' => [['f' => 'list|not_in:a,b'], ['c'], true, true],
]);

it('lists a whole enum cast to another type inline, with its names and its sentence', function (): void {
    // The component publishes the cases' integers, so a `$ref` beside `string` would refuse "1", which the
    // server takes. The set is still the whole enum, so its names and its sentence still describe it.
    $cast = convertFieldRules([['string'], ['enum', ['0', '1'], Toggle::class]])->schema['properties']['f'];
    $same = convertFieldRules([['integer'], ['enum', ['0', '1'], Toggle::class]])->schema['properties']['f'];

    expect($cast)->not->toHaveKey('$ref')
        ->and($cast['enum'])->toBe(['0', '1'])
        ->and($cast['x-enum-varnames'])->toBe(['Off', 'On'])
        ->and($cast['description'])->toBe('Whether the switch is on.')
        ->and($same)->toBe(['$ref' => '#/components/schemas/Toggle']);
});

it('refuses every value where a choice list holds no value of the declared type', function (): void {
    // `integer|in:a,b`: no integer is `a` or `b`, so the server refuses every value, and so does the document.
    $property = convertFieldRules([['integer'], ['in', ['a', 'b']]])->schema['properties']['f'];

    expect(json_encode($property))->toBe('{"type":"integer","not":{}}');
});

/*
 * A choice list beside a type rule. Laravel compares the sent value's string with each entry, so the type
 * decides which JSON values can match it. The document takes a value only where its own string is listed —
 * how Laravel 13 compares — and never one the server refuses. A row marked `loose` is one the server may take
 * where the document does not: in another type's spelling, as a bare `integer` takes `"3"`, or through
 * Laravel 12's loose comparison (`"01"` for `"1"`). Every other row the server answers as the document does.
 */
it('publishes a choice list in the type its field declares', function (string $rules, mixed $value, bool $published, bool $loose): void {
    $accepted = Validator::make(['f' => $value], ['f' => $rules])->passes();

    $schema = json_decode((string) json_encode(convertLaravelRules(['f' => $rules])->schema['properties']['f']), flags: JSON_THROW_ON_ERROR);

    expect((new Opis\JsonSchema\Validator)->validate(json_decode((string) json_encode($value), flags: JSON_THROW_ON_ERROR), $schema)->isValid())->toBe($published);

    if ($published || ! $loose) {
        expect($accepted)->toBe($published);
    }
})->with([
    'a listed string' => ['string|in:1,2', '1', true, false],
    'a listed number, sent as one' => ['string|in:1,2', 1, false, false],
    'a listed string, spelled another way' => ['string|in:1,2', '01', false, true],
    'a listed integer' => ['integer|in:1,2,many', 1, true, false],
    'the entry no integer is' => ['integer|in:1,2,many', 'many', false, false],
    'a listed integer, sent as a string' => ['integer|in:1,2,many', '1', false, true],
    // No integer's string is `01` or `1.0`; Laravel 12 compares them with "1" as numbers.
    'an integer listed with a leading zero' => ['integer|in:01', 1, false, true],
    'an integer listed with a decimal point' => ['integer|in:1.0', 1, false, true],
    'an integer beside a fraction' => ['integer|in:1.5', 1, false, false],
    'an integer where no entry is one' => ['integer|in:a,b', 1, false, false],
    'a listed number' => ['numeric|in:0.5,2', 0.5, true, false],
    'a listed whole number' => ['numeric|in:0.5,2', 2, true, false],
    'a number not listed' => ['numeric|in:0.5,2', 1, false, false],
    'a listed number, sent as a string' => ['numeric|in:0.5,2', '0.5', false, true],
    // Laravel compares true as "1" and false as "", so `in:0,1` refuses false.
    'true beside 0 and 1' => ['boolean|in:0,1', true, true, false],
    'false beside 0 and 1' => ['boolean|in:0,1', false, false, false],
    'one beside 0 and 1' => ['boolean|in:0,1', 1, false, true],
    'true beside true and false' => ['boolean|in:true,false', true, false, false],
    'false beside true and false' => ['boolean|in:true,false', false, false, false],
    'a listed word' => ['string|in:a,b', 'a', true, false],
    // With no type rule, an all-integer list still reads as integers.
    'a listed integer, untyped' => ['in:1,2', 1, true, false],
    'a listed integer as a string, untyped' => ['in:1,2', '1', false, true],
]);

/*
 * A client drops the time from a field that says `format: date`, and the action never gets it.
 */
it('publishes a date rule no narrower than the server reads it', function (string $rules, string $value, bool $accepted, bool $published): void {
    $schema = json_decode((string) json_encode(convertLaravelRules(['f' => $rules])->schema['properties']['f']), flags: JSON_THROW_ON_ERROR);

    expect(Validator::make(['f' => $value], ['f' => $rules])->passes())->toBe($accepted)
        ->and((new Opis\JsonSchema\Validator)->validate($value, $schema)->isValid())->toBe($published);
})->with([
    'a day' => ['date', '2026-12-01', true, true],
    'a time' => ['date', '2026-12-01T09:00:00Z', true, true],
    'a time without a zone' => ['date', '2026-12-01 09:00', true, true],
    'a relative word, which the note says' => ['date', 'tomorrow', false, true],
    'a time, after a day' => ['date|after:2024-01-01', '2026-12-01T09:00:00Z', true, true],
    'a time, after a day, with no date rule' => ['after:2024-01-01', '2026-12-01T09:00:00Z', true, true],
    'a day, before a time' => ['before:2030-01-01 09:00:00', '2026-12-01', true, true],
    'a time where the format is a day' => ['date|date_format:Y-m-d|after:2024-01-01', '2026-12-01T09:00:00Z', false, false],
]);

/*
 * A number the rule may refuse for its places is published all the same: `multipleOf: 0.01` is
 * refused for 19.99 by validators that divide floats, so the note says it instead.
 */
it('publishes a decimal as the server takes it', function (string $rules, mixed $value, bool $published, bool $accepted): void {
    $schema = json_decode((string) json_encode(convertLaravelRules(['f' => $rules])->schema['properties']['f']), flags: JSON_THROW_ON_ERROR);

    expect(Validator::make(['f' => $value], ['f' => $rules])->passes())->toBe($accepted)
        ->and((new Opis\JsonSchema\Validator)->validate(json_decode((string) json_encode($value), flags: JSON_THROW_ON_ERROR), $schema)->isValid())->toBe($published);
})->with([
    'the places asked for' => ['decimal:2', '12.50', true, true],
    'a number that lost its zero, which the note says' => ['decimal:2', 12.50, true, false],
    'a number that has them' => ['decimal:2', 12.55, true, true],
    'a number of the fewest places' => ['decimal:1,4', 12.5, true, true],
    'a number, beside string' => ['string|decimal:2', 12.55, false, false],
    'a number below its bound' => ['decimal:2|min:20', 12.55, false, false],
    'a sign and no whole part' => ['decimal:2', '-.25', true, true],
    'too few' => ['decimal:2', '12.5', false, false],
    'too many' => ['decimal:2', '12.500', false, false],
    'none' => ['decimal:2', '12', false, false],
    'none, where none may be' => ['numeric|decimal:0,2', '0', true, true],
    'a trailing point' => ['decimal:0,2', '12.', true, true],
    'a point alone' => ['decimal:0,2', '.', false, false],
    'a whole number' => ['decimal:0,2', 12, true, true],
    'a fraction' => ['decimal:0,2', 12.5, true, true],
    'a fraction of too many places' => ['decimal:0,2', 12.125, true, false],
    'an exponent' => ['decimal:0,2', '1e2', false, false],
    'a word' => ['decimal:0,2', 'ten', false, false],
    'a whole number as a string, of no places' => ['decimal:0', '12', true, true],
    'a fraction, of no places' => ['decimal:0', 12.5, false, false],
    'below its bound' => ['decimal:0,2|min:10', 9, false, false],
    'a string below it, which the note says' => ['decimal:0,2|min:10', '9', true, false],
    'a string longer than its bound' => ['decimal:0,2|max:3', '1.25', true, true],
]);

/*
 * `Rule::enum` asks the enum's `tryFrom()`, which takes a case's own spelling and no other, reads a number as
 * an integer first, and reads false as 0 for an int-backed enum.
 */
it('publishes an enum rule\'s cases in the type its field declares', function (string $type, string $enum, mixed $value, bool $accepted, bool $published): void {
    expect(Validator::make(['f' => $value], ['f' => [$type, Rule::enum($enum)]])->passes())->toBe($accepted);

    $values = array_map(strval(...), array_map(static fn (BackedEnum $case): int|string => $case->value, $enum::cases()));
    $property = convertFieldRules([[$type], ['enum', $values, $enum]])->schema['properties']['f'];
    $schema = json_decode((string) json_encode($property), flags: JSON_THROW_ON_ERROR);

    expect((new Opis\JsonSchema\Validator)->validate(json_decode((string) json_encode($value), flags: JSON_THROW_ON_ERROR), $schema)->isValid())->toBe($published);
})->with([
    'true, as the case 1' => ['boolean', Toggle::class, true, true, true],
    'false, as the case 0' => ['boolean', Toggle::class, false, true, true],
    'an integer a case spells' => ['integer', Measure::class, 2, true, true],
    'a number a case spells' => ['numeric', Measure::class, 2, true, true],
    // 1 is "1" to `tryFrom()`, and the case is "1.0".
    'an integer a case spells another way' => ['integer', Measure::class, 1, false, false],
    'a number a case spells another way' => ['numeric', Measure::class, 1, false, false],
    // 0.5 is 0 to `tryFrom()`, so no fraction matches a case.
    'a fraction a case spells' => ['numeric', Measure::class, 0.5, false, false],
]);

it('states no uniqueness where no keyword says what distinct does', function (array $rules, string $field, array $expected): void {
    expect(convertLaravelRules($rules)->schema['properties'][$field])->toBe($expected);
})->with([
    // Laravel compares an object's values, and `uniqueItems` speaks only about an array's.
    'the values of an object' => [['meta' => 'additional_properties:{"type":"string"}', 'meta.*' => 'string|distinct'], 'meta', ['type' => 'object', 'additionalProperties' => ['type' => 'string']]],
    // Nothing says the items are scalars, and an array item is never compared.
    'untyped items' => [['tags.*' => 'distinct'], 'tags', ['type' => 'array', 'items' => []]],
]);

it('maps type + format + choice + regex + date_format rules', function (): void {
    $schema = convertLaravelRules([
        'email' => 'required|email',
        'id' => 'uuid',
        'status' => 'in:draft,published',
        'slug' => 'regex:/^[a-z]+$/',
        'when' => 'date_format:Y-m-d',
    ])->schema;

    expect($schema['properties']['email'])->toBe(['type' => 'string', 'format' => 'email', 'example' => 'user@example.com'])
        ->and($schema['properties']['id'])->toBe(['type' => 'string', 'format' => 'uuid', 'example' => '3fa85f64-5717-4562-b3fc-2c963f66afa6'])
        ->and($schema['properties']['status'])->toBe(['type' => 'string', 'enum' => ['draft', 'published'], 'x-enum-varnames' => ['Draft', 'Published'], 'x-enumNames' => ['Draft', 'Published'], 'example' => 'draft'])
        ->and($schema['properties']['slug'])->toBe(['type' => 'string', 'pattern' => '^[a-z]+\\n?$', 'example' => 'example'])
        ->and($schema['properties']['when'])->toBe(['type' => 'string', 'format' => 'date', 'description' => 'Expected format: Y-m-d', 'example' => '2024-01-01'])
        ->and($schema['required'])->toBe(['email']);
});

it('switches to multipart and documents the confirmed partner', function (): void {
    $file = convertLaravelRules(['avatar' => 'required|image', 'name' => 'string']);
    $confirmed = convertLaravelRules(['password' => 'required|string|confirmed'])->schema;

    expect($file->mediaType)->toBe('multipart/form-data')
        ->and($file->schema['properties']['avatar'])->toBe(['type' => 'string', 'format' => 'binary', 'description' => 'An image file.'])
        ->and($confirmed['properties'])->toHaveKeys(['password', 'password_confirmation'])
        ->and($confirmed['required'])->toBe(['password', 'password_confirmation'])
        // The partner is validated by the same rule, so it accepts exactly what the field does — every
        // type word, not the first one or a `string` fallback standing in for a union.
        ->and(convertFieldRules([['array_or_object'], ['confirmed']])->schema['properties']['f_confirmation'])
        ->toBe(['type' => ['array', 'object']]);
});

/**
 * The vocabulary guard: the dataset is derived from every transformer's declared handledRuleNames(),
 * so a name added to a transformer without a row here fails automatically. Each declared name must
 * route to exactly one transformer — no gap (a declared name its own supports() rejects) and no
 * overlap (two transformers claiming the same name).
 *
 * @return iterable<string, array{string}>
 */
function handledRuleNameRows(): iterable
{
    foreach (ValidationIntegration::transformers() as $transformer) {
        foreach ($transformer->handledRuleNames() as $name) {
            yield $name => [$name];
        }
    }
}

it('routes every declared rule name to exactly one transformer', function (string $name): void {
    $rule = ValidationRule::of($name);
    $matching = array_filter(
        ValidationIntegration::transformers(),
        static fn ($transformer): bool => $transformer->supports($rule),
    );

    expect($matching)->toHaveCount(1);
})->with(handledRuleNameRows());

/**
 * A nullable field the rules left as either container. `null` joins the words the field already carries
 * under the default policy and takes a branch of its own beside them under `anyof` — the node assembling
 * itself reads that `type` keyword the same way a rule asking what the field is does, so a union survives
 * both readings intact rather than one of them collapsing it.
 */
it('widens an undecided container for null under either nullable policy', function (): void {
    $folded = convertLaravelRules(['meta' => 'array_or_object|nullable'])->schema['properties']['meta'];
    $branched = convertLaravelRules(
        ['meta' => 'array_or_object|nullable'],
        new RepresentationPolicy(nullable: 'anyof'),
    )->schema['properties']['meta'];

    expect($folded)->toBe(blankAsNull(['type' => ['array', 'object', 'null']]))
        ->and($branched)->toBe(blankAsNull(['anyOf' => [['type' => 'array'], ['type' => 'object'], ['type' => 'null']]]));
});

/**
 * The other half of reading an authored example against every type word: text that reads as NEITHER
 * container publishes nothing and names both words, rather than standing as the string it was typed as.
 */
it('refuses an authored example that reads as neither container', function (): void {
    $context = vocabularyContext();
    $ordered = (new RuleOrdering)->order(new RuleSet(['f' => [
        ValidationRule::of('array_or_object'),
        ValidationRule::of('example', ['n/a']),
    ]]));

    $result = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, $context);
    $diagnostics = $context->components()->diagnostics();

    expect($result->schema['properties']['f'])->toBe(['type' => ['array', 'object']])
        ->and(array_map(static fn ($d): string => $d->code, $diagnostics))->toBe(['docblock.example-untypable'])
        ->and($diagnostics[0]->message)->toContain('does not read as array/object');
});

/*
 * A stated example is a value for the field as a whole, and `nullable` is part of the field: it admits the
 * null beside whatever else the rules settled. Read against the type words alone — which never carry the
 * null, since nullability is a flag — `example:null` on a nullable integer was refused as not an integer,
 * and on a nullable value list was published as the string `"null"`, which no member of the list is.
 */
it('reads a stated example against the null a nullable field admits', function (string $rules, RepresentationPolicy $policy, mixed $expected): void {
    $context = vocabularyContext($policy);
    $ordered = (new RuleOrdering)->order(new RuleSet(['f' => RuleParsing::tokens($rules)]));
    $field = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, $context)->schema['properties']['f'];

    expect(array_key_exists('example', $field))->toBeTrue()
        ->and($field['example'])->toBe($expected)
        ->and($context->components()->diagnostics())->toBe([]);

    // Held to the field's own published schema by the validator the example audit runs.
    $document = ContractIndex::fromArray([
        'openapi' => '3.2.0',
        'info' => ['title' => 't', 'version' => '1'],
        'paths' => [],
        'components' => ['schemas' => ['Field' => $field]],
    ]);

    expect((new SchemaCheck($document))->check($field['example'], ['components', 'schemas', 'Field'], 'the example'))->toBe([]);
})->with([
    'null on a nullable integer' => ['nullable|integer|example:null', new RepresentationPolicy, null],
    'null on a nullable integer, as an anyOf' => ['nullable|integer|example:null', new RepresentationPolicy(nullable: 'anyof'), null],
    'a number on a nullable integer, as an anyOf' => ['nullable|integer|example:7', new RepresentationPolicy(nullable: 'anyof'), 7],
    'null on a nullable value list' => ['nullable|in:draft,published|example:null', new RepresentationPolicy, null],
    'a member of a nullable value list' => ['nullable|in:draft,published|example:draft', new RepresentationPolicy, 'draft'],
    'a number in a nullable numeric list' => ['nullable|in:1,2|example:2', new RepresentationPolicy, 2],
]);

it('refuses a stated example the field\'s value list does not hold', function (): void {
    // The value list is part of what the field accepts, so a word outside it is no reading of it — and
    // `null` on a list that is NOT nullable is the same refusal, rather than the string `"null"`. The list
    // still pins a value, so the field earns the example its rules generate, and the warning says that
    // one stands in for the refused one rather than that the field has none.
    $context = vocabularyContext();
    $ordered = (new RuleOrdering)->order(new RuleSet([
        'f' => RuleParsing::tokens('in:draft,published|example:active'),
        'g' => RuleParsing::tokens('in:draft,published|example:null'),
    ]));
    $properties = (new DefaultValidationRulesToSchema(ValidationIntegration::transformers()))->convert($ordered, $context)->schema['properties'];

    expect($properties['f']['example'] ?? 'none')->toBe('draft')
        ->and($properties['g']['example'] ?? 'none')->toBe('draft')
        ->and(array_map(static fn ($d): string => $d->message, $context->components()->diagnostics()))->toBe([
            'The example on field "f" ("active") does not read as "draft"/"published", so it is not published; where the field\'s rules pin a value, an example generated from them is published instead.',
            'The example on field "g" ("null") does not read as "draft"/"published", so it is not published; where the field\'s rules pin a value, an example generated from them is published instead.',
        ]);
});

it('raises an info diagnostic for a rule no transformer handles', function (): void {
    // Every rule the framework ships is read, so the one left is a name an application or a package
    // registers with `Validator::extend()`: the field stays permissive and the unhandled contract holds.
    $result = convertLaravelRules(['token' => 'string|postcode']);

    expect($result->schema['properties']['token'])->toBe(['type' => 'string'])
        ->and($result->diagnostics)->toHaveCount(1)
        ->and($result->diagnostics[0]->code)->toBe('validation.rule-unhandled');
});

/**
 * The real Laravel vocabulary honouring `representation.examples.formats`: an `email` rule still writes
 * `format: email`, and the sample beside it is the one the document configured. Only the formats named
 * move — this is the merge, seen from the vocabulary that produces the formats in the first place.
 */
it('illustrates a Laravel format rule with the document\'s configured sample', function (): void {
    $policy = RepresentationPolicy::fromConfig(['examples' => ['formats' => [
        'email' => 'jane@example.com',
        'ip' => '198.51.100.7',
    ]]]);

    $schema = convertLaravelRules([
        'contact' => 'required|email',
        'host' => 'required|ip',
        'site' => 'required|url',
        'ref' => 'required|uuid',
    ], $policy)->schema;

    expect($schema['properties']['contact'])->toBe(['type' => 'string', 'format' => 'email', 'example' => 'jane@example.com'])
        ->and($schema['properties']['host'])->toBe(['type' => 'string', 'format' => 'ip', 'example' => '198.51.100.7'])
        // Not configured, so untouched: the documentation-reserved constants stand.
        ->and($schema['properties']['site'])->toBe(['type' => 'string', 'format' => 'uri', 'example' => 'https://example.com'])
        ->and($schema['properties']['ref'])->toBe(['type' => 'string', 'format' => 'uuid', 'example' => '3fa85f64-5717-4562-b3fc-2c963f66afa6']);
});

it('falls back to the built-in sample where a later Laravel rule narrows the field past the configured one', function (): void {
    $policy = RepresentationPolicy::fromConfig(['examples' => ['formats' => ['email' => 'jane.doe+billing@example.com']]]);

    $result = convertLaravelRules(['contact' => 'required|email|max:20'], $policy);

    expect($result->schema['properties']['contact'])
        ->toBe(['type' => 'string', 'format' => 'email', 'maxLength' => 20, 'example' => 'user@example.com'])
        ->and(array_map(static fn ($d): string => $d->code, $result->diagnostics))->toBe(['config.format-sample-rejected'])
        ->and($result->diagnostics[0]->message)->toContain('field "contact"')
        ->and($result->diagnostics[0]->message)->toContain('maxLength');
});

it('emits byte-identical properties when no format sample is configured', function (array $configured): void {
    $fields = ['contact' => 'required|email', 'site' => 'required|url', 'ref' => 'required|uuid'];

    $bare = convertLaravelRules($fields);
    $configuredResult = convertLaravelRules($fields, RepresentationPolicy::fromConfig($configured));

    expect(json_encode($configuredResult->schema))->toBe(json_encode($bare->schema))
        ->and($configuredResult->diagnostics)->toBe([]);
})->with([
    'nothing configured' => [[]],
    'an empty formats map' => [['examples' => ['formats' => []]]],
    'a format none of these fields carries' => [['examples' => ['formats' => ['duration' => 'PT1H']]]],
]);

it('describes the field-reference forms of date-comparison and numeric-comparison rules', function (): void {
    // A field-reference comparison target is a runtime relationship: the numeric bound isn't a literal
    // so it can't be emitted, and a non-date target can't claim a `format`. Both degrade to a
    // description alongside the field's own type.
    $afterField = convertFieldRules([['string'], ['after', ['start_date']]])->schema['properties']['f'];
    expect($afterField)->toBe(['type' => 'string', 'description' => 'Must be a date after start_date.']);

    $gtField = convertFieldRules([['integer'], ['gt', ['minimum_qty']]])->schema['properties']['f'];
    expect($gtField)->toBe(['type' => 'integer', 'description' => 'Must be greater than minimum_qty.']);
});
