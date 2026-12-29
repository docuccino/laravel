<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports;

use Docuccino\Attributes\BodyParameter;
use Docuccino\Laravel\Tests\Fixtures\AdoptedUnion\Answer as Reply;
use Docuccino\Laravel\Tests\Fixtures\AdoptedUnion\AnswerRequest;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Tone as Palette;

/** Names the sealed union its rules are built into by this file's `Reply`, and `Tone` by its `Palette`. */
#[BodyParameter(name: 'answer', type: 'Reply|null')]
#[BodyParameter(name: 'tone', type: 'Palette')]
final class ReplyRequest extends AnswerRequest {}
