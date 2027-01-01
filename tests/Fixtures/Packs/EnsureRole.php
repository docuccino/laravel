<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Packs;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A role check as an application writes one itself: `role:admin,editor`, any of them. */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        abort_unless($request->user() !== null, 401);
        abort_unless(in_array($request->user()->role ?? null, $roles, true), 403);

        return $next($request);
    }
}
