<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Versioning\Overlapping\Forms;

use Docuccino\Attributes\Versioning\ApiVersionChange;
use Docuccino\Attributes\Versioning\AppliesTo;
use Docuccino\Attributes\Versioning\RenamedResponseField;
use Workbench\App\Data\FormData;

/** The last link, on one of the operations publishing the shape, so that operation gets a copy of its own. */
#[ApiVersionChange(since: '2026-06-01', description: 'The forms list publishes `name` where it published `heading`.')]
#[AppliesTo('GET /api/versioned-forms')]
#[RenamedResponseField(schema: FormData::class, from: 'heading', to: 'name')]
final class OnlyTheListSaidHeading {}
