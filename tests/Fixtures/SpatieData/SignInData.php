<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\SpatieData;

use Docuccino\Attributes\Hidden;
use Spatie\LaravelData\Data;

/** A Data object with a member its document leaves out, which the action leaves out of the answer too. */
final class SignInData extends Data
{
    public function __construct(public string $email, public AuthorData $author, #[Hidden] public string $code) {}
}
