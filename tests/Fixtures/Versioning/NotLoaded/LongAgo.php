<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Versioning\NotLoaded;

use Docuccino\Attributes\Versioning\ApiVersionChange;
use Docuccino\Attributes\Versioning\RenamedResponseField;

/** Shipped before the document's version, so nothing has to know the class it names. */
#[ApiVersionChange(since: '2026-01-01', description: 'A change.')]
#[RenamedResponseField(schema: 'App\Gone\LongAgoData', from: 'a', to: 'b')]
final class LongAgo {}
