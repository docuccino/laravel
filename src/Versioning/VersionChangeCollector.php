<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Versioning;

use Docuccino\Attributes\Versioning\ApiVersionChange;
use Docuccino\Attributes\Versioning\AppliesTo;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\Context\AttributeSet;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Laravel\Routing\AttributeCollector;
use Docuccino\Laravel\Support\DeclaredClasses;
use ReflectionClass;

/**
 * Reads `documents.*.api_version.changes` into the version changes that document derives an older
 * shape from. Reflection only: nothing here parses or folds a line of the application, and an
 * attribute argument has to be a constant expression, so a change cannot be written as a closure over
 * the document the way every runtime migrations package writes one. It is not that nothing can run —
 * {@see AttributeCollector} states what instantiating an attribute does and does not guarantee.
 *
 * What it read is put in order by {@see VersionChangeSet::ordered()}.
 *
 * @internal
 */
final readonly class VersionChangeCollector implements VersionChangeSource
{
    public function __construct(
        private string $basePath,
        private AttributeCollector $attributes = new AttributeCollector,
    ) {}

    public function collect(DocumentConfig $document): VersionChangeSet
    {
        [$directories, $diagnostics] = ChangeDirectories::resolve($this->basePath, $document);

        $changes = [];

        foreach ($directories as $dir) {
            // A directory the resolver returned but the filesystem has not got — it has already said
            // so, and opening one raises out of the iterator rather than reading nothing.
            if (! is_dir($dir)) {
                continue;
            }

            foreach (DeclaredClasses::in($dir) as $class) {
                $change = $this->declare($class, $diagnostics);
                if ($change !== null) {
                    $changes[] = $change;
                }
            }
        }

        return VersionChangeSet::ordered($changes, $document, $diagnostics);
    }

    /**
     * @param  class-string  $class
     * @param  list<Diagnostic>  $diagnostics
     */
    private function declare(string $class, array &$diagnostics): ?VersionChange
    {
        $reflection = new ReflectionClass($class);

        $attributes = $this->attributesOf($reflection, $diagnostics);
        $declaration = $attributes->first(ApiVersionChange::class);
        if ($declaration === null) {
            // A helper sitting beside the changes is not a change. Nothing to report: the directory is
            // the application's, and only an #[ApiVersionChange] claims to be read from it.
            return null;
        }

        $since = trim($declaration->since);
        if ($since === '') {
            $diagnostics[] = VerbDiagnostics::unapplicable($class, 'its #[ApiVersionChange] names no version, so nothing can tell which versions it applies to');

            return null;
        }

        $selectors = [];
        foreach ($attributes->all(AppliesTo::class) as $appliesTo) {
            $selector = trim($appliesTo->operation);
            if ($selector === '') {
                $diagnostics[] = VerbDiagnostics::unapplicable($class, 'one of its #[AppliesTo] declarations names no operation');

                continue;
            }

            $selectors[] = $selector;
        }

        return new VersionChange(
            class: $class,
            since: $since,
            description: trim($declaration->description),
            verbs: VerbOrder::read($attributes, $class, $diagnostics),
            selectors: array_values(array_unique($selectors)),
        );
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @param  list<Diagnostic>  $diagnostics
     */
    private function attributesOf(ReflectionClass $class, array &$diagnostics): AttributeSet
    {
        return $this->attributes->collectOne(
            $class,
            $class->getName(),
            static function (Diagnostic $diagnostic) use (&$diagnostics): void {
                $diagnostics[] = $diagnostic;
            },
        );
    }
}
