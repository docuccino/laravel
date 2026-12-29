<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BuildFailure;

use Illuminate\Routing\Controller;
use Vendor\Absent\Rates;

/** A controller whose constructor asks for a class from a package that is not installed. */
final class UninstalledController extends Controller
{
    public function __construct(public readonly Rates $rates) {}

    public function index(): void {}
}
