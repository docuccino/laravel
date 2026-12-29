<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\PlainSides;

use Docuccino\Attributes\BodyParameter;

/** Takes a reply and sends one back. */
final class ReplyController
{
    #[BodyParameter(name: 'reply', type: Reply::class)]
    public function store(): void {}

    public function show(): Reply
    {
        return new Reply('Yes', null, 'Ada');
    }
}
