<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Versioning;

use Docuccino\Attributes\Versioning\ApiVersionChange;
use Docuccino\Attributes\Versioning\AppliesTo;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Extensions\Context\AttributeSet;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Schema\SchemaIdentity;
use Docuccino\Core\Versioning\DeclaredChange;
use Docuccino\Core\Versioning\DeclaredVersions;
use Docuccino\Core\Versioning\VerbDiagnostics;
use Docuccino\Core\Versioning\VersionChange;
use Docuccino\Core\Versioning\VersionChangeSet;
use Docuccino\Core\Versioning\VersionChangeSource;
use Docuccino\Core\Versioning\VersionEdit;
use Docuccino\Laravel\Config\ConfiguredDocuments;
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
 * What it read is checked and put in order by {@see DeclaredVersions}.
 *
 * @internal
 */
final readonly class VersionChangeCollector implements VersionChangeSource
{
    private const string SAVE_AS_UTF8 = 'Save the file that declares it as UTF-8, which is all a document can be written in.';

    public function __construct(
        private string $basePath,
        private ConfiguredDocuments $documents,
        private AttributeCollector $attributes = new AttributeCollector,
    ) {}

    public function collect(DocumentConfig $document): VersionChangeSet
    {
        ['declared' => $declared, 'diagnostics' => $diagnostics] = $this->declared($document);
        $set = $declared->collect($document);

        return new VersionChangeSet($set->changes, $set->order, [...$diagnostics, ...$set->diagnostics], $set->published);
    }

    /**
     * What the document declares as it stands, and what could not be read of it, each said once.
     *
     * @return array{declared: DeclaredVersions, diagnostics: list<Diagnostic>}
     */
    public function declared(DocumentConfig $document): array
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

        $said = [];
        foreach ($diagnostics as $diagnostic) {
            $said[$diagnostic->code."\0".$diagnostic->message] ??= $diagnostic;
        }

        $declared = new DeclaredVersions($changes, $this->documents->apiVersions());
        $version = $document->apiVersion();
        $applied = $version === null ? [] : array_map(static fn (VersionChange $change): string => $change->class, $declared->collect($document)->after($version));

        return ['declared' => new DeclaredVersions(
            array_map(static fn (DeclaredChange $change): DeclaredChange => in_array($change->name, $applied, true) ? self::identified($change) : $change, $changes),
            $declared->published,
        ), 'diagnostics' => array_values($said)];
    }

    /**
     * @param  class-string  $class
     * @param  list<Diagnostic>  $diagnostics
     */
    private function declare(string $class, array &$diagnostics): ?DeclaredChange
    {
        $reflection = new ReflectionClass($class);

        $attributes = $this->attributesOf($reflection, $diagnostics);
        $declaration = $attributes->first(ApiVersionChange::class);
        if ($declaration === null) {
            // A helper sitting beside the changes is not a change. Nothing to report: the directory is
            // the application's, and only an #[ApiVersionChange] claims to be read from it.
            return null;
        }

        $edits = [];
        foreach (DeclaredEdits::of($attributes) as $edit) {
            if (self::isText($edit->toArray())) {
                $edits[] = $edit;
            } else {
                $diagnostics[] = VerbDiagnostics::unapplicable($class, 'one of its declarations has text that is not UTF-8', self::SAVE_AS_UTF8);
            }
        }

        $change = new DeclaredChange(
            name: $class,
            since: $declaration->since,
            description: $declaration->description,
            appliesTo: array_map(static fn (AppliesTo $appliesTo): string => $appliesTo->operation, $attributes->all(AppliesTo::class)),
            edits: $edits,
        );
        if (! self::isText([$change->since, $change->description, ...$change->appliesTo])) {
            $diagnostics[] = VerbDiagnostics::unapplicable($class, 'its version, its description or what it applies to is not UTF-8', self::SAVE_AS_UTF8);

            return null;
        }

        return $change;
    }

    /** With what each class it names pins, asked only of a change that is applied: it loads the class. */
    private static function identified(DeclaredChange $change): DeclaredChange
    {
        return new DeclaredChange($change->name, $change->since, $change->description, $change->appliesTo, array_map(
            static fn (VersionEdit $edit): VersionEdit => $edit->identifiedBy(self::pinned($edit->schema), self::pinned($edit->type)),
            $change->edits,
        ));
    }

    private static function pinned(string $class): ?string
    {
        $class = ltrim(trim($class), '\\');

        return $class === '' ? null : SchemaIdentity::id($class);
    }

    /** @param  array<array-key, mixed>  $said */
    private static function isText(array $said): bool
    {
        return array_filter($said, static fn (mixed $part): bool => is_string($part) && ! mb_check_encoding($part, 'UTF-8')) === [];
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
