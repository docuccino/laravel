<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Versioning\Overlapping\Forms;

use Docuccino\Attributes\Versioning\AddedEnumValue;
use Docuccino\Attributes\Versioning\ApiVersionChange;
use Docuccino\Attributes\Versioning\RemovedEnumValue;
use Docuccino\Attributes\Versioning\RenamedRequestField;
use Workbench\App\Enums\FormVisibility;
use Workbench\App\Http\Requests\StoreVersionedFormRequest;

/** The verbs the rest of the chain leaves out: a value on each side of a set, and a request field. */
#[ApiVersionChange(since: '2026-06-01', description: 'Forms can be shared with invitees rather than unlisted, and are created with `title`.')]
#[RenamedRequestField(schema: StoreVersionedFormRequest::class, from: 'name', to: 'title')]
#[AddedEnumValue(enum: FormVisibility::class, value: 'invited')]
#[RemovedEnumValue(enum: FormVisibility::class, value: 'unlisted', name: 'Unlisted', description: 'Reachable by link, and left out of every index.')]
final class UnlistedBecameInvited {}
