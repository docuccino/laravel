<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Versioning\NotUtf8;

use Docuccino\Attributes\Versioning\ApiVersionChange;
use Docuccino\Attributes\Versioning\RemovedResponseField;
use Docuccino\Attributes\Versioning\RenamedResponseField;
use Workbench\App\Data\FormData;

/** One edit in Latin-1, and one that can be written. */
#[ApiVersionChange(since: '2026-09-01', description: 'A change.')]
#[RemovedResponseField(schema: FormData::class, field: 'cafe', description: "Le caf\xE9.")]
#[RenamedResponseField(schema: FormData::class, from: 'name', to: 'title')]
final class Edit {}
