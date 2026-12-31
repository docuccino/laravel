<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Packs;

use Closure;
use Docuccino\Attributes\RuleSchema;
use Illuminate\Contracts\Validation\ValidationRule;

/** A rule its author already documented, which outranks what a pack says. */
#[RuleSchema(type: 'string', format: 'from-attribute')]
final class AnnotatedAccountNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void {}
}
