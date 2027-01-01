<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests;

use Docuccino\Laravel\DocuccinoServiceProvider;
use Docuccino\Laravel\Testing\AssertsApiContract;
use Docuccino\Laravel\Tests\Fixtures\Eloquent\Gadget;
use Docuccino\Laravel\Tests\Fixtures\Eloquent\Widget;
use Docuccino\Laravel\Tests\Support\BuildSettings;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Routing\Router;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Workbench\App\Http\Controllers\BrokenController;
use Workbench\App\Http\Controllers\FormController;
use Workbench\App\Http\Controllers\IntegrationsController;
use Workbench\App\Http\Controllers\LedgerQueryController;
use Workbench\App\Http\Controllers\SecretController;
use Workbench\App\Http\Controllers\ValidationController;
use Workbench\App\Http\Controllers\WidgetController;
use Workbench\App\Http\Controllers\WidgetQueryController;

/**
 * The base testbench case for the Laravel adapter: registers the package provider and the
 * workbench routes exercised by the feature tests (plain, route-model-bound, attribute-decorated,
 * closure, excluded, and a deliberately-broken route).
 */
abstract class TestCase extends Orchestra
{
    // The documented setup, so the contract tests exercise the automatic request capture the way a real
    // suite gets it rather than a wiring of their own.
    use AssertsApiContract;

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [DocuccinoServiceProvider::class];
    }

    /**
     * The default `viewer.middleware` includes the `web` group, whose session/cookie encryption
     * needs an application key — set a fixed one so the viewer feature tests run as a real app would.
     * (`app.url` is pinned too, but in `phpunit.xml`: it is read before this runs.)
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:AckfSECXIvnK5r28GVIWUAxmbBSjTsmF0FYqwoDL18E=');

        // The framework config is left exactly as testbench loaded it — the shipped
        // `config/docuccino.php`, whole. That is the point rather than an omission: the file carries
        // only what boot and a viewer request read, so every test in the suite runs on the real split
        // instead of on a trimmed copy of it, and a `config.stale-php-keys` warning firing anywhere is
        // a defect in the shipped file rather than an artefact of this harness.

        // The packages register no aliases; these are the ones their documentation tells an application to add in
        // its `bootstrap/app.php`, and they reach the router the way those do, with the HTTP kernel.
        $app->afterResolving(HttpKernel::class, static function (HttpKernel $kernel): void {
            $kernel->setMiddlewareAliases([
                ...$kernel->getMiddlewareAliases(),
                'permission' => PermissionMiddleware::class,
                'role' => RoleMiddleware::class,
                'role_or_permission' => RoleOrPermissionMiddleware::class,
                'abilities' => CheckAbilities::class,
                'ability' => CheckForAnyAbility::class,
            ]);
        });

        // A morph map for the /api/attachments models, registered as an application would. No workbench
        // model declares a morphTo, so no type column publishes it; MorphTypeColumnTest sets its own.
        Relation::morphMap(['widget' => Widget::class, 'gadget' => Gadget::class], false);
    }

    /**
     * Every test starts on the shipped `docuccino.yaml`, read the way the product reads it
     * ({@see BuildSettings}). Bound here rather than in `defineEnvironment()` because the provider
     * registers its own binding afterwards and would win.
     */
    protected function setUp(): void
    {
        parent::setUp();

        BuildSettings::boot();

        // api/moderated-forms documents authorization requirements, so the default document opts into
        // the spatie/laravel-permission integration. Doing it here rather than in the shipped file
        // keeps the opt-in default for real apps while the permission goldens stay byte-stable.
        BuildSettings::set('documents.default.integrations.permission.enabled', true);
    }

    protected function defineRoutes($router): void
    {
        /** @var Router $router */
        $router->get('api/forms', [FormController::class, 'index']);
        $router->get('api/forms/{form}', [FormController::class, 'show']);
        $router->post('api/widgets', [WidgetController::class, 'store']);
        $router->post('api/tickets', [ValidationController::class, 'store']);
        $router->get('api/secret', [SecretController::class, 'index']);
        $router->get('api/broken', [BrokenController::class, 'ghost']);
        $router->get('api/ping', static fn () => response()->json(['pong' => true]));

        // Query Builder (scripted trace), rate limiting, spatie/laravel-permission, and a withTrashed
        // route-model binding.
        $router->get('api/widget-query', [WidgetQueryController::class, 'index']);
        // Include + sparse-fieldset allow-lists, so a golden locks those two enums and their prose.
        $router->get('api/ledger-query', [LedgerQueryController::class, 'index']);
        $router->get('api/rate-limited', [FormController::class, 'index'])->middleware('throttle:60,1');
        $router->get('api/moderated-forms', [FormController::class, 'index'])->middleware('permission:moderate forms,web');
        $router->get('api/archived-forms/{form}', [FormController::class, 'show'])->withTrashed();
        // An authenticated + authorized route: the implicit 401 (auth middleware) and 403 (can:
        // middleware) responses through the full pipeline into the golden. It uses the session `web` guard
        // so no Sanctum/Passport security scheme lands in the default doc — the 401 doesn't depend on one
        // being configured.
        $router->get('api/guarded-forms', [FormController::class, 'index'])->middleware(['auth:web', 'can:view']);
        // The 403s that come from a middleware other than the `can:` alias. Each publishes a different
        // signal into the provenance, and none of the three had a golden standing in it: written as its
        // own class name, which is what every static constructor the framework ships renders, the
        // authorization middleware carried no gate and `signed`/`verified` no signal at all — so the
        // response simply went missing and no committed bytes said so.
        $router->get('api/signed-forms', [FormController::class, 'index'])
            ->middleware(ValidateSignature::relative());
        $router->get('api/verified-forms', [FormController::class, 'index'])
            ->middleware(['auth:web', EnsureEmailIsVerified::redirectTo('verification.notice')]);
        $router->get('api/authorized-forms', [FormController::class, 'index'])
            ->middleware(['auth:web', Authorize::using('view')]);
        // And the authenticator itself written as its own class name — what `Authenticate::using()`
        // renders. It decides the implicit 401 and the security requirement together, so a reader that
        // knew only the `auth` alias published this route as PUBLIC: it sits beside `api/guarded-forms`
        // above, whose `auth:web` is the same middleware, so the two 401s are byte-comparable here.
        $router->get('api/authenticated-forms', [FormController::class, 'index'])
            ->middleware(Authenticate::using('web'));
        // And the same middleware opted OUT of, in the other spelling of it: the framework resolves both
        // sides through its alias map before subtracting, so this route really is unauthenticated and
        // owes no 401 and no security requirement — while `api/guarded-forms` above owes both. A golden
        // pins the whole `responses` map, so an absent response is a byte fact like any other, and a 401
        // creeping back onto this route moves committed bytes in five documents.
        $router->get('api/unguarded-forms', [FormController::class, 'index'])
            ->middleware('auth:web')
            ->withoutMiddleware(Authenticate::using('web'));

        // Spatie Data, API Resources, JSON:API, Eloquent and status-code routes.
        $router->post('api/articles', [IntegrationsController::class, 'storeArticle']);
        $router->get('api/article-resources', [IntegrationsController::class, 'listArticleResources']);
        $router->get('api/paginated-articles', [IntegrationsController::class, 'listPaginatedArticles']);
        $router->get('api/json-paginated-articles', [IntegrationsController::class, 'listJsonPaginatedArticles']);
        $router->get('api/article-resources/{id}', [IntegrationsController::class, 'showArticleResource']);
        $router->post('api/created-articles', [IntegrationsController::class, 'storeCreatedArticle']);
        $router->get('api/jsonapi-articles/{id}', [IntegrationsController::class, 'showJsonApiArticle']);
        $router->get('api/model-widgets/{id}', [IntegrationsController::class, 'showWidget']);
        $router->delete('api/model-widgets/{id}', [IntegrationsController::class, 'destroyWidget']);
        $router->post('api/reports', [IntegrationsController::class, 'storeReport']);

        // A polymorphic morph (the anyOf of its models) and a renderable exception the inferred-handler tier
        // documents.
        $router->get('api/attachments/{id}', [IntegrationsController::class, 'showAttachment']);
        $router->post('api/checkout', [IntegrationsController::class, 'checkout']);

        // Two model responses whose published keys are decided by the visibility lists rather than by
        // the column set: a deny-list reaching an append and an eager load, and an allow-list a
        // deny-list narrows further.
        $router->get('api/strongboxes/{id}', [IntegrationsController::class, 'showStrongbox']);
        $router->get('api/showcases/{id}', [IntegrationsController::class, 'showShowcase']);
    }
}
