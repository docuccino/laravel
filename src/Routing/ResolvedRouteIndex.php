<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Routing;

use Docuccino\Core\Extensions\Context\RouteDescriptor;
use Illuminate\Routing\Route;
use Throwable;

/**
 * A side-channel from {@see LaravelRouteResolver}, which reflects every route while filtering, to
 * {@see RouteContextBuilder}, which needs the same {@see Route} and reflection. Keyed by descriptor so
 * the builder reads back O(1) and nothing gets reflected or re-located twice — and so
 * {@see RouteDescriptor} stays framework-agnostic. Bound scoped for a fresh index per build; a
 * container miss just degrades the builder to its own lookup.
 *
 * @internal
 */
final class ResolvedRouteIndex
{
    /**
     * @var array<string, array{route: Route, reflected: ReflectedAction|null, failure: Throwable|string|null, unread?: list<string>}>
     */
    private array $entries = [];

    /**
     * @param  Throwable|string|null  $failure  why the route could not be read, which leaves nothing to build it from
     * @param  list<string>  $unread  the middleware it names that the build could not read
     */
    public function put(RouteDescriptor $descriptor, Route $route, ?ReflectedAction $reflected, Throwable|string|null $failure = null, array $unread = []): void
    {
        $this->entries[self::key($descriptor)] = [
            'route' => $route,
            'reflected' => $failure === null ? $reflected : null,
            'failure' => $failure,
            'unread' => $unread,
        ];
    }

    /**
     * @return array{route: Route, reflected: ReflectedAction|null, failure: Throwable|string|null, unread?: list<string>}|null
     */
    public function get(RouteDescriptor $descriptor): ?array
    {
        return $this->entries[self::key($descriptor)] ?? null;
    }

    /**
     * The descriptor's methods plus its full {@see RouteDescriptor::cacheSignature()}. Wider than this
     * index strictly needs — two entries agreeing on everything but middleware would key alike either
     * way — and deliberately so: a narrower key here is a silent overwrite of one route's reflection by
     * another's, which method and URI alone would cause for two routes on different hosts.
     */
    private static function key(RouteDescriptor $descriptor): string
    {
        return implode(',', $descriptor->methods)."\0".$descriptor->cacheSignature();
    }
}
