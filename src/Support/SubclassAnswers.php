<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Support;

use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Inference\TypeEngine;

/**
 * Who knows whether the application answers a class of exception otherwise than its subclasses.
 *
 * @internal
 */
interface SubclassAnswers
{
    /** Whether a subclass may be what is thrown here, and is answered in its own way. */
    public function differ(ThrownException $exception, TypeEngine $engine): bool;
}
