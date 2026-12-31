<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BuildFailure;

use Vendor\Contracts\Store;

/** Kept for a package that is not installed here: the interface it implements is not there, so loading it throws. */
final class RedisStore implements Store
{
    public string $region = 'eu';

    public function get(string $key): ?string
    {
        return $key === '' ? null : $key;
    }
}
