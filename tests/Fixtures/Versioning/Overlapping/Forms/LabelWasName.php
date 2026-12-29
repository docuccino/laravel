<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Versioning\Overlapping\Forms;

use Docuccino\Attributes\Versioning\ApiVersionChange;
use Docuccino\Attributes\Versioning\RemovedResponseField;
use Docuccino\Attributes\Versioning\RenamedResponseField;
use Workbench\App\Data\FormData;

/** The second link of the chain `Archive\TitleWasLabel` starts, in the same version, beside a removal on the same shape. */
#[ApiVersionChange(since: '2026-09-01', description: 'A form publishes `label` where it published `name`, and no longer publishes `subtotal`.')]
#[RenamedResponseField(schema: FormData::class, from: 'name', to: 'label')]
#[RemovedResponseField(schema: FormData::class, field: 'subtotal', type: 'integer')]
final class LabelWasName {}
