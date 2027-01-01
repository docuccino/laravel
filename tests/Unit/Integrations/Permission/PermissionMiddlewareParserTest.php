<?php

declare(strict_types=1);

use Docuccino\Core\Packs\PackMiddleware;
use Docuccino\Laravel\Integrations\Permission\PermissionExtension;

/**
 * Dataset coverage over the three middleware forms, pipe-separated any-of lists, and the optional
 * `,guard` suffix, plus the non-permission degradation (the parse map is the table).
 */
it('parses each permission middleware form', function (string $middleware, string $type, array $values, ?string $guard): void {
    $requirement = packedRequirements(PermissionExtension::class, $middleware)[0] ?? null;

    expect($requirement)->not->toBeNull();
    expect($requirement['grant'])->toBe($type === 'role_or_permission' ? 'roleOrPermission' : $type)
        ->and($requirement['values'])->toBe($values)
        ->and($requirement['realm'])->toBe($guard);
})->with([
    'single role' => ['role:admin', 'role', ['admin'], null],
    'single permission' => ['permission:edit articles', 'permission', ['edit articles'], null],
    'role_or_permission' => ['role_or_permission:editor|edit articles', 'role_or_permission', ['editor', 'edit articles'], null],
    'permission with guard' => ['permission:publish articles,web', 'permission', ['publish articles'], 'web'],
    'role any-of pipe list' => ['role:manager|writer', 'role', ['manager', 'writer'], null],
    'permission any-of with guard' => ['permission:edit|publish,api', 'permission', ['edit', 'publish'], 'api'],
    'RoleMiddleware ::using() FQCN' => ['Spatie\\Permission\\Middleware\\RoleMiddleware:admin', 'role', ['admin'], null],
    'PermissionMiddleware ::using() FQCN with guard' => ['Spatie\\Permission\\Middleware\\PermissionMiddleware:edit articles,web', 'permission', ['edit articles'], 'web'],
    'RoleOrPermissionMiddleware ::using() FQCN any-of' => ['Spatie\\Permission\\Middleware\\RoleOrPermissionMiddleware:editor|edit', 'role_or_permission', ['editor', 'edit'], null],
]);

it('returns null for a non-permission middleware', function (string $middleware): void {
    expect(packedRequirements(PermissionExtension::class, $middleware))->toBe([]);
})->with([
    'auth' => ['auth:sanctum'],
    'throttle' => ['throttle:60,1'],
    'permission-like prefix' => ['permissions:edit'],
    'empty values' => ['permission:'],
]);

it('describes each requirement type, marking multi-value pipe lists as any-of', function (): void {
    $describe = static fn (string $middleware): string => PackMiddleware::note(packedRequirements(PermissionExtension::class, $middleware));

    expect($describe('permission:edit articles'))->toBe('Requires permission: edit articles')
        ->and($describe('role:admin|owner'))->toBe('Requires any of these roles: admin, owner')
        ->and($describe('permission:edit|publish'))->toBe('Requires any of these permissions: edit, publish')
        ->and($describe('role_or_permission:editor'))->toBe('Requires role or permission: editor')
        ->and($describe('role_or_permission:editor|admin'))->toBe('Requires any of these roles or permissions: editor, admin');
});
