<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BuildFailure;

use Docuccino\Core\Extensions\Contracts\RouteFilter;
use Illuminate\Routing\Controller;

/** A controller whose constructor asks for an interface nothing is bound to. */
final class UnboundController extends Controller
{
    public function __construct(public readonly RouteFilter $filter) {}

    public function index(): void {}
}
