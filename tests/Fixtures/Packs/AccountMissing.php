<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Packs;

use RuntimeException;

/** Has no status, so the framework sends a 500. */
class AccountMissing extends RuntimeException {}
