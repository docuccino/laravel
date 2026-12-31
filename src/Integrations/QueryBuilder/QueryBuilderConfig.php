<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\QueryBuilder;

/**
 * The `spatie/laravel-query-builder` settings that name the request keys. An app can rename
 * `filter`/`sort`/`include`/`fields` under `query-builder.parameters.*`, so documented names have to
 * follow the effective config. A pure value object, dataset-testable in isolation.
 *
 * When the config bag is missing entirely — package installed but its namespace never merged — this falls
 * back to the package defaults and records `recovered = false`, so the extension can say so in a
 * diagnostic instead of quietly assuming.
 *
 * {@see $filterDescriptions} is the one member that does NOT come from the package's bag: it is
 * Docuccino's own per-document `integrations.query_builder.filter_descriptions`, threaded on by
 * {@see withFilterDescriptions()} because the prose it replaces is decided here.
 */
final readonly class QueryBuilderConfig
{
    /** The major whose minting/expansion grammar the documented enums encode. */
    private const SUPPORTED_MAJOR = 7;

    /** The release that added `filter_value_splitting_enabled`; an older one splits whatever it says. */
    private const SPLITTING_SWITCH = '7.2.1';

    /**
     * @param  array<string, string>  $filterDescriptions  filter kind => the sentence that leads its
     *                                                     description, from the document's own config
     * @param  list<string>  $lenient
     * @param  bool  $filterSplitting  `query-builder.filter_value_splitting_enabled`: false leaves the value
     *                                 of a filter with no `->delimiter()` of its own whole
     */
    public function __construct(
        public string $filter = 'filter',
        public string $sort = 'sort',
        public string $include = 'include',
        public string $fields = 'fields',
        public bool $recovered = true,
        // The package throws InvalidFilter/Sort/Includes (400) for anything unknown unless EVERY
        // `disable_*_exception` is set. On by default, so QB operations document a 400.
        public bool $strict = true,
        // The lists whose own switch is set: what they don't know is dropped, not refused.
        public array $lenient = [],
        // `query-builder.suffixes.*`: a bare-string include also legalizes its Count/Exists forms
        // under these suffixes, so they shape the documented include enum. An empty suffix is kept
        // as written — Spatie's Str::endsWith skips empty needles, so it neither matches nor mints.
        public string $countSuffix = 'Count',
        public string $existsSuffix = 'Exists',
        // `query-builder.delimiter`: what sort/include/filter values split on. The comma-array list
        // modelling is only truthful on the default; anything else degrades the lists.
        public string $delimiter = ',',
        // The installed package major. Below v7 the include grammar differs (the explicit factory
        // itself minted Count/Exists + partials) and the old config keys are not read, so the
        // sort/include enums degrade to plain strings.
        public int $spatieMajor = self::SUPPORTED_MAJOR,
        public array $filterDescriptions = [],
        public bool $filterSplitting = true,
    ) {}

    /**
     * A copy carrying the document's `integrations.query_builder.filter_descriptions`, MERGED over the
     * built-in table rather than replacing it: only the kinds named here are overridden, and every
     * other kind keeps its default sentence (the merge itself happens at lookup, in
     * {@see QueryBuilderParameters::filterKindDescription()}).
     *
     * Non-string entries are dropped — a sentence is a string — and a key naming no filter kind is kept
     * as configured so nothing silently rewrites the reader's config; it simply never matches, and
     * `ConfigDiagnostics` names it.
     */
    public function withFilterDescriptions(mixed $configured): self
    {
        $descriptions = [];
        foreach (is_array($configured) ? $configured : [] as $kind => $sentence) {
            if (is_string($sentence)) {
                $descriptions[(string) $kind] = $sentence;
            }
        }

        return new self(
            filter: $this->filter,
            sort: $this->sort,
            include: $this->include,
            fields: $this->fields,
            recovered: $this->recovered,
            strict: $this->strict,
            countSuffix: $this->countSuffix,
            existsSuffix: $this->existsSuffix,
            delimiter: $this->delimiter,
            spatieMajor: $this->spatieMajor,
            filterDescriptions: $descriptions,
            filterSplitting: $this->filterSplitting,
        );
    }

    /**
     * The config one filter's values are read under: its own `->delimiter()` in place of the configured
     * one, which is what Spatie splits that filter on, and the empty delimiter (no splitting) where it set
     * none and splitting is turned off. A delimiter of its own splits whatever the switch says, as Spatie's
     * `filterValueSplittingDisabled()` asks only of a filter without one. Everything else is the document's.
     */
    public function forFilter(QbEntry $filter): self
    {
        $delimiter = $filter->delimiter ?? ($this->filterSplitting ? $this->delimiter : '');
        if ($delimiter === $this->delimiter) {
            return $this;
        }

        return new self(
            filter: $this->filter,
            sort: $this->sort,
            include: $this->include,
            fields: $this->fields,
            recovered: $this->recovered,
            strict: $this->strict,
            countSuffix: $this->countSuffix,
            existsSuffix: $this->existsSuffix,
            delimiter: $delimiter,
            spatieMajor: $this->spatieMajor,
            filterDescriptions: $this->filterDescriptions,
            filterSplitting: $this->filterSplitting,
        );
    }

    /**
     * Built from the effective bag under the INSTALLED package version, which decides the grammar the bag
     * is read in ({@see majorOf()}, {@see readsSplittingSwitch()}).
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromInstalled(array $config, ?string $version): self
    {
        return self::fromArray($config, self::majorOf($version), self::readsSplittingSwitch($version));
    }

    /**
     * Built from the effective `query-builder` config bag; an empty one yields defaults, unrecovered.
     * `filter_value_splitting_enabled` is read only where the installed package reads it, and as Spatie
     * reads it: present and falsy turns splitting off.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config, int $spatieMajor = self::SUPPORTED_MAJOR, bool $readsSplittingSwitch = true): self
    {
        if ($config === []) {
            return new self(recovered: false, spatieMajor: $spatieMajor);
        }

        $parameters = is_array($config['parameters'] ?? null) ? $config['parameters'] : [];
        $suffixes = is_array($config['suffixes'] ?? null) ? $config['suffixes'] : [];

        $lenient = array_keys(array_filter([
            'filters' => ($config['disable_invalid_filter_query_exception'] ?? false) === true,
            'sorts' => ($config['disable_invalid_sort_query_exception'] ?? false) === true,
            'includes' => ($config[self::includeExceptionKey($spatieMajor)] ?? false) === true,
        ]));

        return new self(
            filter: self::string($parameters, 'filter', 'filter'),
            sort: self::string($parameters, 'sort', 'sort'),
            include: self::string($parameters, 'include', 'include'),
            fields: self::string($parameters, 'fields', 'fields'),
            strict: count($lenient) < 3,
            lenient: $lenient,
            countSuffix: self::rawString($suffixes, 'count', 'Count'),
            existsSuffix: self::rawString($suffixes, 'exists', 'Exists'),
            delimiter: self::rawString($config, 'delimiter', ','),
            spatieMajor: $spatieMajor,
            filterSplitting: ! $readsSplittingSwitch
                || ! array_key_exists('filter_value_splitting_enabled', $config)
                || (bool) $config['filter_value_splitting_enabled'],
        );
    }

    /**
     * The key that turns off the invalid-include exception, which v7 renamed from the plural
     * `disable_invalid_includes_query_exception` to the singular form. The INSTALLED major decides which
     * one to read, never both: a v6 config file left behind by an upgrade still carries the plural key,
     * and v7 ignores it, so honouring either spelling would document no `400` where the server throws one.
     */
    private static function includeExceptionKey(int $spatieMajor): string
    {
        return $spatieMajor >= self::SUPPORTED_MAJOR
            ? 'disable_invalid_include_query_exception'
            : 'disable_invalid_includes_query_exception';
    }

    /**
     * The major of a composer version string. Null or an unparseable version (`dev-main`) reads as the
     * supported major: composer is the only supported install path, so a runtime API that can't answer
     * is a test-harness artifact, not an old install.
     */
    public static function majorOf(?string $version): int
    {
        return $version !== null && preg_match('/^v?(\d+)\./', $version, $matches) === 1
            ? (int) $matches[1]
            : self::SUPPORTED_MAJOR;
    }

    /**
     * Whether the installed package reads `filter_value_splitting_enabled`, which a patch release of the
     * supported major added. An unparseable version reads as current, as {@see majorOf()} does.
     */
    public static function readsSplittingSwitch(?string $version): bool
    {
        if ($version === null || preg_match('/^v?(\d+(?:\.\d+)*)/', $version, $matches) !== 1) {
            return true;
        }

        return version_compare($matches[1], self::SPLITTING_SWITCH, '>=');
    }

    /** Whether the installed package predates the grammar the sort/include enums encode. */
    public function legacyPackage(): bool
    {
        return $this->spatieMajor < self::SUPPORTED_MAJOR;
    }

    /** Whether list values split on the comma the array modelling serialises. */
    public function splitsOnComma(): bool
    {
        return $this->delimiter === ',';
    }

    /**
     * Whether an allow-list is published as a value enum, and therefore whether the SDK member names
     * that ride on it reach the document at all. The one predicate both the emitter and the collision
     * report read: a custom delimiter degrades the list to a plain string exactly as an old package
     * does, so a report deriving its own answer would claim names nobody can see.
     */
    public function mintsNames(): bool
    {
        return ! $this->legacyPackage() && ($this->splitsOnComma() || $this->delimiter === '');
    }

    /** The bracketed `fields[<type>]`-style key for a sparse-fieldset member. */
    public function fieldsKey(string $type): string
    {
        return sprintf('%s[%s]', $this->fields, $type);
    }

    /**
     * @param  array<array-key, mixed>  $parameters
     */
    private static function string(array $parameters, string $key, string $default): string
    {
        $value = $parameters[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * Like {@see string()} but an empty string is a value, not an omission — Spatie honors an empty
     * suffix or delimiter as written.
     *
     * @param  array<array-key, mixed>  $config
     */
    private static function rawString(array $config, string $key, string $default): string
    {
        $value = $config[$key] ?? null;

        return is_string($value) ? $value : $default;
    }
}
