<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BuildFailure;

use Vendor\Absent\BaseController;

/** A controller whose parent comes from a package that is not installed, so loading it throws. */
final class OrphanController extends BaseController
{
    public function index(): void {}
}
