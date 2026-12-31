<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Packs;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A rule whose limits are constructor arguments, one with a default. */
class WordLimit implements ValidationRule
{
    public const int LONGEST = 40;

    /** @param list<string> $allowed */
    public function __construct(protected int $longest = 40, protected array $allowed = [], protected ?int $shortest = null) {}

    public function longest(int $longest): static
    {
        $this->longest = $longest;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || mb_strlen($value) > $this->longest) {
            $fail('The :attribute is too long.');
        }
    }
}
