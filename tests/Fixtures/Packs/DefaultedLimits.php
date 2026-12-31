<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Packs;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A default written each way PHP allows: a value, the class's own constant, another class's, and one worked out. */
final class DefaultedLimits implements ValidationRule
{
    public const int OWN = 8;

    public function __construct(
        public int $value = 4,
        public int $own = self::OWN,
        public int $elsewhere = WordLimit::LONGEST,
        public int $workedOut = WordLimit::LONGEST * 2,
        public ?string $missing = null,
        public int|string $either = 5,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void {}
}
