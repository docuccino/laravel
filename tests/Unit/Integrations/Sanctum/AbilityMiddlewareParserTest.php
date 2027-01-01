<?php

declare(strict_types=1);

use Docuccino\Laravel\Integrations\Sanctum\SanctumAbilitiesExtension;

/**
 * Dataset coverage over every ability-middleware prefix (short aliases + the ability and legacy-scope
 * FQCN forms) and the unknown-entry degradation contract (design coverage standards).
 */
it('parses each ability-middleware form into a match-typed requirement', function (string $middleware, ?string $match, array $abilities): void {
    $requirement = packedRequirements(SanctumAbilitiesExtension::class, $middleware)[0] ?? null;

    if ($match === null) {
        expect($requirement)->toBeNull();

        return;
    }

    expect($requirement)->not->toBeNull()
        ->and($requirement['match'])->toBe($match)
        ->and($requirement['values'])->toBe($abilities);
})->with([
    'abilities: is all-of' => ['abilities:read,write', 'all', ['read', 'write']],
    'ability: is any-of' => ['ability:read,write', 'any', ['read', 'write']],
    'abilities: single' => ['abilities:publish', 'all', ['publish']],
    'ability: single' => ['ability:publish', 'any', ['publish']],
    'spaces trimmed, empties dropped' => ['abilities:read, , write', 'all', ['read', 'write']],
    // A colon INSIDE the ability name survives: only the leading prefix is stripped, then the remainder
    // is split on commas — so `abilities:mail:read` is the single ability `mail:read`.
    'colon-bearing ability name preserved' => ['abilities:mail:read', 'all', ['mail:read']],
    'multiple colon-bearing abilities' => ['abilities:mail:read,mail:write', 'all', ['mail:read', 'mail:write']],
    'CheckAbilities FQCN is all-of' => ['Laravel\\Sanctum\\Http\\Middleware\\CheckAbilities:read,write', 'all', ['read', 'write']],
    'CheckForAnyAbility FQCN is any-of' => ['Laravel\\Sanctum\\Http\\Middleware\\CheckForAnyAbility:read', 'any', ['read']],
    'legacy CheckScopes FQCN is all-of' => ['Laravel\\Sanctum\\Http\\Middleware\\CheckScopes:read,write', 'all', ['read', 'write']],
    'legacy CheckForAnyScope FQCN is any-of' => ['Laravel\\Sanctum\\Http\\Middleware\\CheckForAnyScope:read,write', 'any', ['read', 'write']],
    'unknown middleware degrades to null' => ['auth:sanctum', null, []],
    'ability-like prefix ignored' => ['abilityx:read', null, []],
    'empty ability list degrades to null' => ['abilities:', null, []],
]);
