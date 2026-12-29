<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\PlainSides;

use Docuccino\Attributes\Description;
use Docuccino\Attributes\Example;
use Docuccino\Attributes\Hidden;
use Docuccino\Attributes\Mock;

/** A plain class that holds itself, says something PHP cannot construct, and has a default a client may lean on. */
#[Hidden('score')]
#[Mock(faker: 'word', property: 'nickname')]
final readonly class Reply
{
    public function __construct(
        /**
         * What was said, for whoever maintains this.
         *
         * @example from-the-docblock
         */
        #[Description(text: 'What was said.')]
        #[Example('from-the-attribute')]
        #[Mock(faker: 'sentence')]
        public string $text,
        public ?Reply $answers,
        /** Who said it. */
        #[Description(5)]
        public string $author,
        /** @example many */
        public int $likes = 0,
        #[Hidden]
        public string $address = '',
    ) {}
}
