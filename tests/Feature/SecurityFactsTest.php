<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Facts\FactsBundle;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Tests\Fixtures\OperationFacts\StatedAccessController;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\BundledHeadersExtension;
use Docuccino\Laravel\Tests\Support\BundledRequestExtension;
use Docuccino\Laravel\Tests\Support\BundledSecurityExtension;
use Docuccino\Laravel\Tests\Support\FactsCollector;
use Docuccino\Laravel\Tests\Support\FactsCollectorEnd;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Routing\Router;
use Laravel\Passport\Passport;

/*
 * Who may call an operation, written as a bundle and read back: the same document and the same diagnostics. And
 * where it does not read back, never a document that shows as open what the application protects.
 */
beforeEach(function (): void {
    app()->instance(TypeEngine::class, WorkbenchEngine::make());
    Passport::tokensCan(['read' => 'Read data', 'write' => 'Write data']);

    /** @var Router $router */
    $router = app('router');
    $stateful = 'Laravel\\Sanctum\\Http\\Middleware\\EnsureFrontendRequestsAreStateful';
    $route = static fn (string $name, string $action, array $middleware) => $router->get('api/access/'.$name, [StatedAccessController::class, $action])->middleware($middleware);
    $route('public', 'byRoute', []);
    $route('either', 'byRoute', ['auth:sanctum', $stateful]);
    $route('scoped', 'byRoute', ['scopes:read,write']);
    $route('any-scope', 'byRoute', ['scope:read,write']);
    $route('permitted', 'byRoute', ['permission:edit|publish,web', 'role:admin', 'role_or_permission:owner']);
    $route('abilities', 'byRoute', ['auth:sanctum', 'abilities:read,write', 'ability:list,show', 'permission:edit']);
    $route('able', 'able', ['auth:sanctum']);
    $route('optional', 'optional', ['auth:sanctum']);
    $route('open', 'open', ['auth:sanctum', 'permission:edit']);
    $route('declared', 'declared', ['auth:sanctum']);

    $access = ['info' => ['title' => 'Access', 'version' => '1.0.0'], 'routes' => ['include' => ['api/access/*']]];
    setDocuments([
        // What the middleware shows, in schemes the integrations define.
        'found' => [...$access, 'integrations' => ['permission' => ['enabled' => true], 'passport' => ['url' => 'https://id.example.com']]],
        // What the project says, in schemes of its own.
        'configured' => [...$access, 'security' => [
            'auth_middleware' => 'auth*',
            'schemes' => ['main' => ['type' => 'http', 'scheme' => 'bearer'], 'key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key']],
            'default' => [['main' => []], ['key' => []]],
        ]],
        // What holds for every operation that asks for nothing itself.
        'documented' => [...$access, 'security' => [
            'auth_middleware' => 'auth*',
            'default' => [['key' => []]],
            'schemes' => ['main' => ['type' => 'http', 'scheme' => 'bearer'], 'key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key']],
            'document' => [['main' => []]],
        ]],
    ]);
});

afterEach(function (): void {
    Passport::tokensCan([]);
    removeFragmentCacheDirs('security-facts');
});

/** What each operation says of who may call it, by path. */
$access = static fn (string $document): array => array_map(
    static fn (array $item): array => array_intersect_key($item['get'], ['security' => true, 'x-permissions' => true, 'x-abilities' => true]),
    json_decode($document, true)['paths'],
);

it('says who may call each operation, from a bundle', function () use ($access): void {
    $found = $access(BundledBuild::from(BundledBuild::collect('found')[0], 'found')[0]);

    expect($found['/api/access/public'])->toBe([])
        ->and($found['/api/access/either'])->toBe(['security' => [['sanctumToken' => []], ['sanctumStateful' => []]]])
        ->and($found['/api/access/scoped'])->toBe(['security' => [['passport' => ['read', 'write']]]])
        ->and($found['/api/access/any-scope'])->toBe(['security' => [['passport' => ['read']], ['passport' => ['write']]]])
        ->and($found['/api/access/permitted']['x-permissions'])->toBe([
            ['type' => 'permission', 'values' => ['edit', 'publish'], 'guard' => 'web'],
            ['type' => 'role', 'values' => ['admin']],
            ['type' => 'role_or_permission', 'values' => ['owner']],
        ])
        ->and($found['/api/access/abilities']['x-abilities'])->toBe([
            ['match' => 'all', 'abilities' => ['read', 'write']],
            ['match' => 'any', 'abilities' => ['list', 'show']],
        ])
        ->and($found['/api/access/optional'])->toBe(['security' => [[], ['sanctumToken' => []]]])
        ->and($found['/api/access/open'])->toBe(['security' => []])
        ->and($found['/api/access/declared']['security'])->toBe([['main' => ['read', 'write']], ['key' => []]]);
});

it('says what the project configured, from a bundle', function () use ($access): void {
    $configured = $access(BundledBuild::from(BundledBuild::collect('configured')[0], 'configured')[0]);

    expect($configured['/api/access/public'])->toBe([])
        ->and($configured['/api/access/able']['security'])->toBe([['main' => []], ['key' => []]])
        ->and($configured['/api/access/optional']['security'])->toBe([[], ['main' => []], ['key' => []]]);
});

/** Read off the document rather than the facts, which the reader does for itself. */
it('says of each operation what the document does of who may call it', function (string $key) use ($access): void {
    [$json, [$direct]] = BundledBuild::collect($key);
    $document = json_decode($direct, true)['security'] ?? [];
    $said = array_column(json_decode($json, true)['operations'], null, 'path');
    $published = $access($direct);

    expect(array_map(static fn (array $entry): array => $entry['security'], $said))
        ->toEqual(array_map(static fn (array $operation): array => $operation['security'] ?? $document, $published))
        ->and($said['/api/access/permitted']['authorization'])->toBe($key === 'found' ? [
            ['grant' => 'permission', 'match' => 'any', 'values' => ['edit', 'publish'], 'realm' => 'web'],
            ['grant' => 'role', 'match' => 'any', 'values' => ['admin']],
            ['grant' => 'roleOrPermission', 'match' => 'any', 'values' => ['owner']],
        ] : [])
        ->and($said['/api/access/public']['authorization'])->toBe([])
        ->and($json)->toContain('"security":[{},{"');
})->with(['found', 'documented']);

it('builds the same document from its facts, cold, warm and in parallel', function (string $key): void {
    expectSameFromBundle($key, 'security-facts');
})->with(['found', 'configured', 'documented']);

/**
 * With no catalogue, each set of scopes is another `passport`, and the document tells them apart by what they
 * hold. The bundle has to say those names, not `passport` and `passport_2`, which turn on which route came first.
 */
it('names contested schemes as the document does', function (): void {
    Passport::tokensCan([]);
    app('router')->get('api/access/other-scope', [StatedAccessController::class, 'byRoute'])->middleware('scope:other');
    [$json, [$document, $diagnostics]] = BundledBuild::collect('found');
    $schemes = array_keys(json_decode($document, true)['components']['securitySchemes']);
    $collision = static fn (array $diagnostic): bool => $diagnostic['code'] === 'components.name-collision';

    expect(array_keys(json_decode($json, true)['securitySchemes']))->toEqualCanonicalizing($schemes)
        ->and($json)->not->toContain('passport_2"');

    // That they were contested is found while the document is assembled, when what the adapter reports is gone.
    expect(array_filter($diagnostics, $collision))->not->toBe([])
        ->and(BundledBuild::from($json, 'found'))->toBe([$document, array_values(array_filter($diagnostics, static fn (array $diagnostic): bool => ! $collision($diagnostic)))]);
});

/** Without this the tests above would pass on a stand-in that ignored what it was given. */
it('builds another document from another bundle', function (string $path, Closure $change): void {
    [$json, $direct] = BundledBuild::collect('found');
    $bundle = json_decode($json);
    $operation = array_values(array_filter($bundle->operations, static fn (stdClass $each): bool => $each->path === '/api/access/'.$path))[0];
    $before = serialize($bundle);
    $change($operation->facts, $bundle);
    // The entry says so too. In each row the fact of its kind stated last is the one published.
    $last = array_column($operation->facts, null, 'fact');
    $operation->security = $last['security']->anyOf ?? [];
    $operation->authorization = $last['authorization']->requires ?? [];

    expect(serialize($bundle))->not->toBe($before)
        ->and(BundledBuild::from((string) json_encode($bundle), 'found')[0])->not->toBe($direct[0]);
})->with([
    'with no facts' => ['either', function (array &$facts): void {
        $facts = [];
    }],
    'with one scheme fewer' => ['either', fn (array &$facts) => array_pop($facts[0]->anyOf)],
    'with the other scheme first' => ['either', fn (array &$facts) => $facts[0]->anyOf = array_reverse($facts[0]->anyOf)],
    'with one scope fewer' => ['scoped', fn (array &$facts) => array_pop($facts[0]->anyOf[0]->passport)],
    'with nobody let in unasked' => ['optional', function (array &$facts): void {
        array_shift($facts[1]->anyOf);
    }],
    'without what an attribute overruled' => ['optional', function (array &$facts): void {
        array_shift($facts);
    }],
    'with another role' => ['permitted', fn (array &$facts) => $facts[0]->requires[1]->values = ['owner']],
    'with a role for a permission' => ['permitted', fn (array &$facts) => $facts[0]->requires[0]->grant = 'role'],
    'with another realm' => ['permitted', fn (array &$facts) => $facts[0]->requires[0]->realm = 'api'],
    'with any ability for all of them' => ['able', fn (array &$facts) => $facts[0]->requires[0]->match = 'any'],
    'with another note' => ['able', fn (array &$facts) => $facts[0]->note = 'Ask first.'],
    'with another scheme behind the name' => ['either', fn (array &$facts, stdClass $bundle) => $bundle->securitySchemes->sanctumToken->scheme = 'basic'],
]);

/**
 * The one mistake this must never make. Every fact about who may call an operation is damaged in every way, one at
 * a time, and each operation then says all it said before or is not in the document.
 */
it('never publishes an operation as easier to call than it is', function (string $key, Closure $damage) use ($access): void {
    [$json, [$direct]] = BundledBuild::collect($key);
    $expected = $access($direct);
    $tried = 0;

    foreach (json_decode($json)->operations as $at => $operation) {
        foreach ($operation->facts as $index => $fact) {
            if ($fact->affects !== 'security') {
                continue;
            }

            $bundle = json_decode($json);
            $changed = $damage($bundle->operations[$at]->facts[$index]);
            if ($changed === false) {
                continue;
            }
            $bundle->operations[$at]->facts[$index] = $changed;
            $tried++;

            $read = BundledBuild::read((string) json_encode($bundle), $key);
            $published = $access(BundledBuild::publish($read, $key));

            expect($read->problems())->not->toBe([])
                ->and($published)->toBe(array_diff_key($expected, [$operation->path => true]));
        }
    }

    expect($tried)->toBeGreaterThan(0);
})->with(['found', 'configured', 'documented'])->with([
    'not a fact' => [fn (stdClass $fact) => null],
    'a kind from a later version' => [fn (stdClass $fact) => (object) [...(array) $fact, 'fact' => 'security.v2']],
    'about something else' => [fn (stdClass $fact) => (object) [...(array) $fact, 'affects' => 'query']],
    'a member from a later version' => [fn (stdClass $fact) => (object) [...(array) $fact, 'alsoNeeds' => ['mfa']]],
    'a layer it may not claim' => [fn (stdClass $fact) => (object) [...(array) $fact, 'layer' => 'config']],
    'nobody to have said it' => [fn (stdClass $fact) => (object) [...(array) $fact, 'producer' => null]],
    'a rank in words' => [fn (stdClass $fact) => (object) [...(array) $fact, 'specificity' => 'high']],
    'requirements by name' => [fn (stdClass $fact) => (object) [...(array) $fact, 'anyOf' => new stdClass, 'requires' => new stdClass]],
    'no requirements at all' => [fn (stdClass $fact) => (object) array_diff_key((array) $fact, ['anyOf' => true, 'requires' => true])],
    'a requirement that is not one' => [fn (stdClass $fact) => (object) [...(array) $fact, 'anyOf' => [...$fact->anyOf ?? [], []], 'requires' => [...$fact->requires ?? [], []]]],
    'one thing asked for that cannot be read' => [function (stdClass $fact): stdClass|false {
        foreach ($fact->anyOf ?? [] as $requirement) {
            foreach (array_keys((array) $requirement) as $scheme) {
                $requirement->{$scheme}[] = 1;

                return $fact;
            }
        }
        foreach ($fact->requires ?? [] as $requirement) {
            $requirement->values[] = 1;

            return $fact;
        }

        // Whoever may call this one was never asked for anything.
        return false;
    }],
]);

/**
 * A fact that is not there at all leaves nothing to report, bar that the entry says otherwise. Where the document
 * would say anything else of who may call the operation, it says nothing of it.
 */
it('never publishes an operation differently because a fact is gone', function (string $key) use ($access): void {
    [$json, [$direct]] = BundledBuild::collect($key);
    // To name no requirement and to need none are the same, where the document has none of its own.
    $document = json_decode($direct, true)['security'] ?? [];
    $whole = static fn (string $built): array => array_map(static fn (array $operation): array => $operation + ['security' => $document], $access($built));
    $expected = $whole($direct);
    $leftOut = 0;

    foreach (json_decode($json)->operations as $at => $operation) {
        foreach ($operation->facts as $index => $fact) {
            if ($fact->affects !== 'security') {
                continue;
            }

            $bundle = json_decode($json);
            array_splice($bundle->operations[$at]->facts, $index, 1);
            $published = $whole(BundledBuild::publish(BundledBuild::read((string) json_encode($bundle), $key), $key));
            $leftOut += count($expected) - count($published);

            expect(array_diff_key($published, [$operation->path => true]))->toBe(array_diff_key($expected, [$operation->path => true]))
                ->and($published[$operation->path] ?? $expected[$operation->path])->toBe($expected[$operation->path]);
        }
    }

    expect($leftOut)->toBeGreaterThan(0);
})->with(['found', 'configured', 'documented']);

it('writes a bundle of one document', function (): void {
    $collector = new FactsCollector;
    Docuccino::extend($collector);
    Docuccino::extend(new FactsCollectorEnd($collector));
    BundledBuild::types(static fn (): GenerationResult => generateDocument(key: 'found'));
    $one = $collector->bundle();
    BundledBuild::types(static fn (): GenerationResult => generateDocument(key: 'configured'));

    expect(array_keys(json_decode($one, true)['securitySchemes']))->not->toContain('main')
        ->and(array_keys(json_decode(BundledBuild::collect('configured')[0], true)['securitySchemes'] ?? []))->not->toContain('sanctumToken')
        ->and(fn (): string => $collector->bundle())->toThrow(LogicException::class);
});

/** An operation the bundle does not have, or whose place in it cannot be read, was not said to be open either. */
it('publishes no operation the bundle does not have', function (Closure $change) use ($access): void {
    [$json, [$direct]] = BundledBuild::collect('found');
    $bundle = json_decode($json);
    $either = array_search('/api/access/either', array_column($bundle->operations, 'path'), true);
    $change($bundle->operations, $either);
    $built = BundledBuild::publish(FactsBundle::read((string) json_encode($bundle)), 'found');

    expect($access($built))->toBe(array_diff_key($access($direct), ['/api/access/either' => true]));
})->with([
    'gone' => [function (array &$operations, int $at): void {
        array_splice($operations, $at, 1);
    }],
    'under a method it cannot read' => [fn (array &$operations, int $at) => $operations[$at]->method = 'FETCH'],
    'with facts that are not a list' => [fn (array &$operations, int $at) => $operations[$at]->facts = null],
    'with another entry after it' => [fn (array &$operations, int $at) => $operations[] = (object) [...(array) $operations[$at], 'security' => [], 'facts' => []]],
    'with another entry before it' => [fn (array &$operations, int $at) => array_unshift($operations, (object) [...(array) $operations[$at], 'security' => [], 'facts' => []])],
    'read once, and not the second time' => [fn (array &$operations, int $at) => $operations[] = (object) [...(array) $operations[$at], 'facts' => [null]]],
]);

/** What the scheme is can be lost, and the document is then invalid and says so, but the operation still asks for it. */
it('still asks for a scheme the bundle does not define', function (Closure $change) use ($access): void {
    [$json, [$direct]] = BundledBuild::collect('found');
    $bundle = json_decode($json);
    $change($bundle);
    BundledBuild::standIn(FactsBundle::read((string) json_encode($bundle)));
    $built = generateDocument(key: 'found');

    expect($access((new UirEmitter)->emit($built->document)))->toBe($access($direct))
        ->and(array_column(diagnosticRecords($built->diagnostics), 'code'))->toContain('security.undefined-scheme');
})->with([
    'none defined' => [function (stdClass $bundle): void {
        unset($bundle->securitySchemes);
    }],
    'one that is not an object' => [fn (stdClass $bundle) => $bundle->securitySchemes->sanctumToken = 'bearer'],
    'one of no type there is' => [fn (stdClass $bundle) => $bundle->securitySchemes->sanctumToken->type = 'bearer'],
]);

it('leaves nothing to write security but the stand-ins', function (): void {
    [$direct, $after] = operationExtensionsBesideStandIns('found', OperationPhase::Security);
    $others = [BundledRequestExtension::class, BundledHeadersExtension::class];

    expect($after)->toBe([...array_fill(0, count($direct) - count($others), BundledSecurityExtension::class), ...$others]);
});

/** The scheme's name may be taken by the time the bundle's is registered, and the operation has to ask for its own. */
it('asks for a scheme under the name it was given', function (): void {
    [$json] = BundledBuild::collect('found');
    $taken = new class implements OperationExtension
    {
        public function phase(): OperationPhase
        {
            return OperationPhase::Parameters;
        }

        public function handle(OperationDraft $operation, RouteContext $context): void
        {
            $context->components->registerSecurityScheme('sanctumToken', ['type' => 'http', 'scheme' => 'digest']);
        }
    };
    Docuccino::extend($taken);
    $document = json_decode(BundledBuild::publish(FactsBundle::read($json), 'found'), true);
    $asked = array_key_first($document['paths']['/api/access/able']['get']['security'][0]);

    expect($document['components']['securitySchemes'][$asked]['scheme'])->toBe('bearer');
});
