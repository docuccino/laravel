<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Validation;

use Docuccino\Core\Extensions\Validation\ValidationRule;

/**
 * What a custom rule class contributes: the rules its `#[RuleSchema]` maps to, whether it carries one at
 * all — an empty one is the author saying the rule has nothing a schema can state — and its declaring
 * file. The file comes back either way — adding the attribute later has to invalidate the fragment too —
 * and so does the constructor's, where the arguments were read by what it declares.
 */
final readonly class CustomRuleFacts
{
    /**
     * @param  list<ValidationRule>  $rules
     */
    public function __construct(
        public array $rules = [],
        public ?string $file = null,
        public bool $annotated = false,
        public ?string $constructorFile = null,
    ) {}
}
