<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BuildFailure;

use Docuccino\Core\Extensions\Context\RouteDescriptor;
use Docuccino\Core\Extensions\Contracts\RouteFilter;

/** A filter that goes by the middleware, which is the half of a route its controller can add to. */
final class AuthenticatedRoutes implements RouteFilter
{
    public function includes(RouteDescriptor $route): bool
    {
        return in_array('auth:web', $route->middleware, true);
    }
}
