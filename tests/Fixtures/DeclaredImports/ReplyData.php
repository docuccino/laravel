<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports;

use Docuccino\Attributes\BodyParameter;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone as Palette;
use Spatie\LaravelData\Data;

/** Means `Tone` by `Palette`. */
#[BodyParameter(name: 'tone', type: 'Palette')]
final class ReplyData extends Data
{
    public function __construct(
        public string $note,
    ) {}
}
