<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Packs;

use Laravel\Sanctum\Http\Middleware\CheckAbilities;

/** An application's own check built on a package's. */
final class EnsureOwnAbility extends CheckAbilities {}
