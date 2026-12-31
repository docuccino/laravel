<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Packs;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A vendor's rule as vendors ship them: no attribute, nothing this build can read. */
final class AccountNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^[A-Z]{2}[0-9A-Z]{13,32}$/', $value) !== 1) {
            $fail('The :attribute is no account number.');
        }
    }
}
