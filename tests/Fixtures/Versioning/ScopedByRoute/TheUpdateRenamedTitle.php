<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Versioning\ScopedByRoute;

use Docuccino\Attributes\Versioning\ApiVersionChange;
use Docuccino\Attributes\Versioning\AppliesTo;
use Docuccino\Attributes\Versioning\RenamedResponseField;
use Workbench\App\Data\FormData;

/** Scoped by the id of a route that answers PUT and PATCH. */
#[ApiVersionChange(since: '2026-09-01', description: 'The update publishes `title` where it published `name`.')]
#[AppliesTo('versioned-forms.update')]
#[RenamedResponseField(schema: FormData::class, from: 'name', to: 'title')]
final class TheUpdateRenamedTitle {}
