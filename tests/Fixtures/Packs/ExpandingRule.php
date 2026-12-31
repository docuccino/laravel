<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Packs;

use Illuminate\Contracts\Validation\CompilableRules;

/** Expands to rules of its own, any of which could loosen the ones beside it. */
abstract class ExpandingRule implements CompilableRules {}
