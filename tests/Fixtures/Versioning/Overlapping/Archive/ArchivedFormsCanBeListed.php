<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Versioning\Overlapping\Archive;

use Docuccino\Attributes\Versioning\AddedOperation;
use Docuccino\Attributes\Versioning\ApiVersionChange;

/** Two selectors for one operation: both name what the change found, so the second has nothing to report. */
#[ApiVersionChange(since: '2026-06-01', description: 'Archived forms can be listed.')]
#[AddedOperation('GET /api/versioned-forms/arch*')]
#[AddedOperation('GET /api/versioned-forms/archived')]
final class ArchivedFormsCanBeListed {}
