<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Versioning\NotUtf8;

use Docuccino\Attributes\Versioning\ApiVersionChange;
use Docuccino\Attributes\Versioning\AppliesTo;
use Docuccino\Attributes\Versioning\RenamedResponseField;
use Workbench\App\Data\FormData;

/** Its scope is in Latin-1, so nothing says which operations it is about. */
#[ApiVersionChange(since: '2026-09-01', description: 'A change.')]
#[AppliesTo("GET /api/caf\xE9")]
#[RenamedResponseField(schema: FormData::class, from: 'nom', to: 'id')]
final class Whole {}
