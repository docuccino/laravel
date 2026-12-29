<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\DeclaredImports;

use Docuccino\Attributes\BodyParameter;
use Docuccino\Laravel\Tests\Fixtures\AdoptedUnion\Answer as Verdict;
use Docuccino\Laravel\Tests\Fixtures\AdoptedUnion\AnswerRequest;
use Docuccino\Laravel\Tests\Fixtures\DeclaredImports\Elsewhere\Finish as Palette;

/** Means `Finish` by `Palette`, where the types it accepts mean `Tone`, and the sealed union by `Verdict`. */
final class ReplyController
{
    public function request(ReplyRequest $request): void {}

    public function data(ReplyData $data): void {}

    #[BodyParameter(name: 'answer', type: 'Verdict|null')]
    public function action(AnswerRequest $request): void {}

    #[BodyParameter(name: 'finish', type: 'Palette')]
    public function both(ReplyRequest $request): void {}
}
