<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Extensions\Context\DocumentContext;
use Docuccino\Core\Extensions\Contracts\DocumentTransformer;
use Docuccino\Core\Extensions\Document\UirDocumentDraft;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;

/** A transformer that asks to run after everything, which one of an application never does. */
#[ExtensionOrder(priority: Priorities::LAST)]
final class MarksLast implements DocumentTransformer
{
    public function transform(UirDocumentDraft $document, DocumentContext $context): void {}
}
