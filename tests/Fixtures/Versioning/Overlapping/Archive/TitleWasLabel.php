<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Versioning\Overlapping\Archive;

use Docuccino\Attributes\Versioning\ApiVersionChange;
use Docuccino\Attributes\Versioning\MadeResponseFieldOptional;
use Docuccino\Attributes\Versioning\RenamedParameter;
use Docuccino\Attributes\Versioning\RenamedResponseField;
use Workbench\App\Data\FormData;

/**
 * Shares its version with `Forms\LabelWasName`, which can only apply once this has put `label` back. Its class name
 * sorts first and its directory is read last, so only the class name can put it there.
 */
#[ApiVersionChange(since: '2026-09-01', description: 'A form publishes `title` where it published `label`, and the search takes `search` where it took `q`.')]
#[RenamedParameter(in: 'query', from: 'q', to: 'search')]
#[RenamedResponseField(schema: FormData::class, from: 'label', to: 'title')]
#[MadeResponseFieldOptional(schema: FormData::class, field: 'publishedAt')]
final class TitleWasLabel {}
