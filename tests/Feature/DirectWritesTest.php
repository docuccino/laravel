<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Facts\OpenApiFact;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Tests\Support\RandomWrites;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Tests\Fixtures\DirectWrites\AnyWrites;
use Docuccino\Laravel\Tests\Fixtures\DirectWrites\InternalOwnerExtension;
use Docuccino\Laravel\Tests\Fixtures\DirectWrites\SuspendedAccountExtension;
use Docuccino\Laravel\Tests\Fixtures\DirectWrites\TenantHeaderExtension;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Workbench\App\Http\Controllers\FormController;

/*
 * An application's own extension writes straight onto an operation and states no fact. The bundle has what it wrote
 * all the same, so the document made of the bundle alone is the one that was built.
 */
beforeEach(function (): void {
    app()->instance(TypeEngine::class, WorkbenchEngine::make());
    config()->set('json-api-paginate', require dirname(__DIR__, 4).'/vendor/spatie/laravel-json-api-paginate/config/json-api-paginate.php');
});

afterEach(function (): void {
    AnyWrites::$write = null;
    removeFragmentCacheDirs('direct-writes');
});

it('sends what an application\'s extensions write, each at its place', function (): void {
    Docuccino::extend(TenantHeaderExtension::class);
    Docuccino::extend(SuspendedAccountExtension::class);
    Docuccino::extend(InternalOwnerExtension::class);
    [$json, $built] = BundledBuild::collect();

    $sent = [];
    foreach (json_decode($json, true)['operations'] as $operation) {
        foreach ($operation['facts'] as $fact) {
            if ($fact['fact'] === OpenApiFact::KIND && $fact['producer'] === 'integration:shop' && $operation['method'] === 'GET') {
                $sent[$operation['path']][$fact['target']] = $fact['value'];
            }
        }
    }
    $header = [
        '/parameters/header:X-Tenant/description' => 'The tenant to act for.',
        '/parameters/header:X-Tenant/required' => true,
        '/parameters/header:X-Tenant/schema/type' => 'string',
    ];

    expect($sent)->toBe([
        '/api/forms' => [
            ...$header,
            '/responses/403/description' => 'The account is suspended.',
            '/responses/403/content/application~1json/schema/properties/reason/type' => 'string',
            '/x-internal-owner' => 'forms-team',
            '/responses/200/description' => 'The forms, as the forms team keeps them.',
        ],
        '/api/forms/{form}' => $header,
    ])->and($built[0])->toContain('X-Tenant')
        ->and(BundledBuild::compiled($json)[0])->toBe($built[0]);
});

it('sends the server a route on its own host is given', function (): void {
    app('router')->domain('{tenant}.example.com')->get('api/zz-hosted', [FormController::class, 'index'])->whereIn('tenant', ['acme', 'globex']);
    [$json, $built] = BundledBuild::collect();
    $sent = array_column(json_decode($json, true)['operations'], 'facts', 'path')['/api/zz-hosted'];
    $published = json_decode($built[0], true)['paths']['/api/zz-hosted']['get'];

    expect($published)->toHaveKey('servers')
        ->and(array_values(array_filter(array_column($sent, 'servers'))))->toBe([$published['servers']]);
});

/** Each is published as it was written, from the bundle too, whether the build was cold, warm or in workers. */
it('sends any write as it is', function (Closure $write, string $published): void {
    AnyWrites::$write = static fn (OperationDraft $operation, RouteContext $context): mixed => $write($operation, Contribution::integration('shop'), $context);
    Docuccino::extend(AnyWrites::class);

    expectSameFromBundle('default', 'direct-writes');
    [$document, $diagnostics] = BundledBuild::collect()[1];
    expect($document)->toContain($published)
        ->and(json_encode($diagnostics))->not->toContain('AnyWrites');
})->with([
    'an empty object, and one with a list\'s names' => [static function (OperationDraft $operation, Contribution $by): void {
        $operation->parameter('query', 'meta')->schema()->set('example', new stdClass, $by);
        $operation->parameter('query', 'meta')->schema()->set('default', (object) ['0' => 'a'], $by);
    }, '"example": {}'],
    'a reference that is only data' => [static fn (OperationDraft $operation, Contribution $by) => $operation->set('x-codegen', ['$ref' => './local.yaml#/x', 'note' => 'data'], $by), './local.yaml#/x'],
    'a reference to nothing' => [static function (OperationDraft $operation, Contribution $by): void {
        $operation->response('409')->content('application/json')->declareShape(['type' => 'object', 'properties' => ['price' => ['$ref' => '#/components/schemas/Nowhere']]], $by);
        $operation->response('410')->set('$ref', '#/components/responses/Nowhere', $by);
    }, '#/components/schemas/Nowhere'],
    'a property of what referred to a component, which nothing then publishes' => [static function (OperationDraft $operation, Contribution $by): void {
        foreach ($operation->responseStatuses() as $status) {
            if ($operation->response($status)->primaryMediaType() !== '') {
                $operation->response($status)->content($operation->response($status)->primaryMediaType())->property('added')->set('type', 'string', $by);
            }
        }
    }, '"added"'],
    // Two that ask for one name, so that it says which of them it is. Nothing publishes the second.
    'components of its own' => [static function (OperationDraft $operation, Contribution $by, RouteContext $context): void {
        $shape = strlen($context->route->uri) % 2 === 0 ? 'integer' : 'number';
        $money = static fn (string $amount): array => ['$ref' => '#/components/schemas/'.$context->components->registerSchema('ShopMoney', ['type' => 'object', 'properties' => [$amount => ['type' => $shape]]])];
        $operation->set('x-price', $money('amount'), $by);
        $operation->parameter('query', 'price')->schema()->set('properties', ['money' => $money('hidden')], $by);
        $operation->parameter('query', 'price')->schema()->property('amount')->set('type', $shape, $by);

        $late = static fn (string $said): string => '#/components/responses/'.$context->components->registerResponse('ShopLate', ['description' => $said]);
        $operation->response('424')->set('$ref', $late('Late.'), $by);
        $operation->response(OperationDraft::UNREAD_STATUS)->set('$ref', $late('Hidden.'), $by);
        $operation->response(OperationDraft::UNREAD_STATUS)->recordStatusPlacement(true);
        $operation->supersedeUnreadStatus('299', Contribution::attribute());
        $operation->removeResponse('299');
    }, '"ShopLate": {'],
    // As an operation that lets a request choose the fields has them: two classes of one name, each in both its shapes.
    'the sparse shapes of two classes that share a name' => [static function (OperationDraft $operation, Contribution $by, RouteContext $context): void {
        foreach (['Shop\Sales', 'Shop\Returns'] as $namespace) {
            $refer = static fn (string $identity): array => $context->components->reference('ShopBill', ['type' => 'object', 'title' => $identity], $identity);
            $operation->set('x-'.strtolower(substr($namespace, 5)), ['sparse' => $refer($namespace.'\Bill#'.ComponentRegistry::SPARSE), 'whole' => $refer($namespace.'\Bill')], $by);
        }
    }, '"SalesShopBillSparse": {'],
    'a draft that was taken out, and is written to all the same' => [static function (OperationDraft $operation, Contribution $by): void {
        [$parameter, $response, $property] = [$operation->parameter('header', 'X-Gone'), $operation->response('418'), $operation->parameter('query', 'kept')->schema()->property('gone')];
        $operation->removeParameter('header', 'X-Gone');
        $operation->removeResponse('418');
        $operation->parameter('query', 'kept')->schema()->removeProperty('gone');
        $parameter->setDescription('Still here?', $by);
        $response->content('application/json')->set('type', 'string', $by);
        $property->set('type', 'string', $by);
    }, '"kept"'],
    'a response nothing describes' => [static fn (OperationDraft $operation) => $operation->response('424'), '"description": "Failed Dependency"'],
]);

/** Nothing is published at a key that is no status, and the author hears of it once for each operation, from a bundle too. */
it('publishes no answer at a key that is no status', function (string $status): void {
    AnyWrites::$write = static function (OperationDraft $operation, RouteContext $context) use ($status): void {
        $operation->response($status)->setDescription('Odd.', Contribution::integration('shop'));
        $operation->response($status)->content('application/json')->property('odd')->set('type', 'string', Contribution::integration('shop'));
        if (str_ends_with($context->route->uri, 'api/forms')) {
            array_map($operation->removeResponse(...), array_diff($operation->responseStatuses(), [$status]));
        }
    };
    Docuccino::extend(AnyWrites::class);

    expectSameFromBundle('default', 'direct-writes');
    [$json, [$document, $diagnostics]] = BundledBuild::collect();
    $paths = json_decode($document, true)['paths'];
    $reported = array_filter($diagnostics, static fn (array $diagnostic): bool => $diagnostic['code'] === 'response.status-invalid');
    expect($document)->not->toContain('Odd.')
        // With no other answer it has none, and nobody makes one up.
        ->and($paths['/api/forms']['get'])->not->toHaveKey('responses')
        ->and($reported)->toHaveCount(count(array_merge(...array_map(array_keys(...), array_values($paths)))))
        ->and(array_values(array_unique(array_column($reported, 'message'))))->toBe(["`integration:shop` gives an answer at `{$status}`, which is no status, so it is left out."])
        ->and($json)->not->toContain('"fact":"openapi","affects":"response:'.$status);
})->with(['4xx', '999', '600', '99', 'abc', '2000', ' 200']);

/** What the rows above did not think of. {@see RandomWrites} finds the methods, so a new one is called too. */
it('sends any writes at all', function (int $seed): void {
    AnyWrites::$write = static function (OperationDraft $operation, RouteContext $context) use ($seed): void {
        $references = array_values(array_unique(ComponentNames::references($operation->freeze()->toArray())));
        (new RandomWrites(crc32($context->route->uri.$context->documentedMethod) + $seed, $references))->to($operation, 25);
    };
    Docuccino::extend(AnyWrites::class);

    expectSameFromBundle('default', 'direct-writes');
    // A write that throws would leave its operation out, and compare nothing.
    expect(json_encode(BundledBuild::collect()[1][1]))->not->toContain('AnyWrites');
})->with(range(1, 6));
