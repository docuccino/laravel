<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Registry;

use Docuccino\Core\Examples\RecordedExampleAudit;
use Docuccino\Core\Extensions\BuiltIn\AttributeExamplesExtension;
use Docuccino\Core\Extensions\BuiltIn\AttributeOverridesExtension;
use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\BuiltIn\EnumSchema;
use Docuccino\Core\Extensions\BuiltIn\ReferencedSchemaDescriptions;
use Docuccino\Core\Extensions\BuiltIn\SharedErrorResponses;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Schema\UnusableBodyDeclarations;
use Docuccino\Core\Links\ResponseLinkAssembly;
use Docuccino\Core\Lint\ExampleSchemaLint;
use Docuccino\Core\Lint\MissingDescriptionLint;
use Docuccino\Core\Lint\OperationIdStyleLint;
use Docuccino\Core\Lint\SensitiveFieldLint;
use Docuccino\Core\Lint\UndocumentedTagLint;
use Docuccino\Core\Lint\UnpinnedRedirectLint;
use Docuccino\Core\Lint\VacuousUnionLint;
use Docuccino\Laravel\Exceptions\DefaultExceptionToResponse;
use Docuccino\Laravel\Extensions\AttributeParametersExtension;
use Docuccino\Laravel\Extensions\AttributeRequestBodyExtension;
use Docuccino\Laravel\Extensions\AttributeResponsesExtension;
use Docuccino\Laravel\Extensions\AttributeSecurityExtension;
use Docuccino\Laravel\Extensions\DeclaredErrorComponentsExtension;
use Docuccino\Laravel\Extensions\EncodedPayloadTypeToSchema;
use Docuccino\Laravel\Extensions\EnumerableTypeToSchema;
use Docuccino\Laravel\Extensions\ErrorResponsesExtension;
use Docuccino\Laravel\Extensions\FrameworkResponseTypeToSchema;
use Docuccino\Laravel\Extensions\IgnoredParametersExtension;
use Docuccino\Laravel\Extensions\ImplicitResponsesExtension;
use Docuccino\Laravel\Extensions\InferredResponsesExtension;
use Docuccino\Laravel\Extensions\MessageBagTypeToSchema;
use Docuccino\Laravel\Extensions\PathParametersExtension;
use Docuccino\Laravel\Extensions\RecordedExamplesExtension;
use Docuccino\Laravel\Extensions\RequestHeadersExtension;
use Docuccino\Laravel\Extensions\RouteServersExtension;
use Docuccino\Laravel\Extensions\SecurityExtension;
use Docuccino\Laravel\Extensions\SignedRouteParametersExtension;
use Docuccino\Laravel\Extensions\UnmatchedIgnoredResponsesExtension;
use Docuccino\Laravel\Extensions\ViewMediaType;
use Docuccino\Laravel\Extensions\ViewTypeToSchema;
use Docuccino\Laravel\Integrations\FormRequest\CopiedInputParameters;
use Docuccino\Laravel\Integrations\FormRequest\ValidationRequestExtension;
use Docuccino\Laravel\Integrations\FrameworkErrors\FrameworkErrorsIntegration;
use Docuccino\Laravel\Integrations\InferredHandler\InferredHandlerIntegration;
use Docuccino\Laravel\Integrations\Support\AuthConfigDigestContributor;
use Docuccino\Laravel\Integrations\Support\PageSizeDefaultExtension;
use Docuccino\Laravel\Integrations\Support\PaginatorTypeToSchema;
use Docuccino\Laravel\Integrations\Validation\ValidationIntegration;
use Docuccino\Laravel\Links\ResponseLinkFacts;
use Docuccino\Laravel\Routing\LaravelRouteResolver;
use Docuccino\Laravel\Support\GatePoliciesDigestContributor;
use Docuccino\Laravel\Support\LeakageDigestContributor;
use Docuccino\Laravel\Versioning\ApiVersionTransformer;
use Docuccino\Laravel\Workflows\WorkflowAssembly;
use Docuccino\Laravel\Workflows\WorkflowStepExtension;

/**
 * The built-in extension set, dogfooding the public API: everything here implements only the core
 * contracts. Class-strings are container-resolved, the core type mappers are stateless instances, and
 * the whole set goes through the same {@see ExtensionRegistry} path as config and programmatic
 * registrations.
 *
 * @internal
 */
final class DefaultExtensions
{
    /**
     * The built-in set gated for one document via {@see IntegrationToggles} (installed AND enabled).
     * Each gated spread sits exactly where its unconditional predecessor did, so ordering is preserved
     * and a document that enables everything resolves to byte-identical output.
     *
     * @return list<class-string|object>
     */
    public static function all(DocumentConfig $document): array
    {
        $toggles = IntegrationToggles::descriptors();
        $enabled = static fn (string $key): array => $toggles[$key]->installed() && $toggles[$key]->enabledFor($document)
            ? $toggles[$key]->extensions()
            : [];

        return [
            LaravelRouteResolver::class,
            PathParametersExtension::class,
            SignedRouteParametersExtension::class,
            AttributeParametersExtension::class,
            // Runs last in the security phase, so every declared header and every scheme the operation
            // requires are there for it to defer to.
            RequestHeadersExtension::class,
            AttributeRequestBodyExtension::class,
            InferredResponsesExtension::class,
            AttributeResponsesExtension::class,
            ErrorResponsesExtension::class,
            ImplicitResponsesExtension::class,
            SecurityExtension::class,
            AttributeSecurityExtension::class,
            // Auth config is the framework's, not any auth package's, so it keys the cache whether or
            // not one of them is installed.
            AuthConfigDigestContributor::class,
            // Gate registrations are the framework's too, and the implicit 403's reachability check
            // reads them off the booted app rather than off any file a route records. What the reading
            // does and does not run is stated in GateInternals.
            GatePoliciesDigestContributor::class,
            // The leakage safelist decides whether a recorded example is published at all, and it is
            // Docuccino's own top-level config: no document's config bag holds it, so nothing else keys
            // a fragment on it.
            LeakageDigestContributor::class,
            AttributeOverridesExtension::class,
            // Reads a committed file of responses a test suite recorded; nothing is executed here.
            RecordedExamplesExtension::class,
            // Finalize: every parameter every producer contributes now exists, so the subtractive
            // #[IgnoreParam] can drop one without a later producer writing it back.
            IgnoredParametersExtension::class,
            // Finalize: every bound a page-size parameter carries has been written, so a fallback outside
            // them can move into prose.
            PageSizeDefaultExtension::class,
            // Finalize: a status only becomes a $ref once a mapper resolves, so this is the first point
            // at which a declared error-component name is known to have reached nothing.
            DeclaredErrorComponentsExtension::class,
            // Finalize: every response, parameter and request body a #[Example] could name now exists.
            AttributeExamplesExtension::class,
            // Finalize, LAST: #[IgnoreResponse] is consulted per producer, so the end of the route's
            // build is the first place that can tell a declaration was never asked about at all.
            UnmatchedIgnoredResponsesExtension::class,
            RouteServersExtension::class,
            // A rendered view answers text/html; the built-in resolver sits in the same gated chain the
            // integrations' media-type matchers do.
            ViewMediaType::class,
            // Error-response chain, first supports() wins (design §6): the app's real error shapes,
            // then framework defaults, then a generic fallback.
            ...InferredHandlerIntegration::extensions(),
            ...FrameworkErrorsIntegration::extensions(),
            DefaultExceptionToResponse::class,
            // FormRequest / inline validate() request documentation; the rule vocabulary registers
            // through the same chain.
            ValidationRequestExtension::class,
            // A key the FormRequest copies from a header or query value: its rules go on that parameter,
            // after the request-header reads have published every header the code may publish.
            CopiedInputParameters::class,
            ...ValidationIntegration::transformers(),
            // Reflection-rich enum schemas (backing values, #[CaseDescription]) — must sit ahead of the
            // core case-names-only mapper.
            EnumSchema::class,
            ...$enabled('api_resources'),
            ...$enabled('timacdonald_json_api'),
            ...$enabled('eloquent'),
            ...$enabled('rate_limit'),
            ...$enabled('spatie_data'),
            ...$enabled('query_builder'),
            ...$enabled('json_api_paginate'),
            ...$enabled('laravel_actions'),
            ...$enabled('sanctum'),
            ...$enabled('passport'),
            ...$enabled('permission'),
            // Ahead of the core mappers: a framework response object and a rendered view are transport,
            // not bodies, and a collection, a validator's message bag and a paginator are the arrays they hold, so none may
            // reach the framework-agnostic class mapper and be reflected into a component.
            FrameworkResponseTypeToSchema::class,
            EncodedPayloadTypeToSchema::class,
            ViewTypeToSchema::class,
            EnumerableTypeToSchema::class,
            MessageBagTypeToSchema::class,
            PaginatorTypeToSchema::class,
            ...DefaultTypeMappers::all(),
            // Collapses an error body repeated across operations into one shared component + $refs.
            // The only document transformer that moves a byte, so everything reading the finished
            // document comes after it.
            SharedErrorResponses::class,
            // Settles what the responses naming one schema say it is, over the hoisted document, so a
            // description agreed by several declarations lands once and two that disagree land nowhere.
            ReferencedSchemaDescriptions::class,
            // Derives the API version this document IS, after the last producer of bytes and before the
            // lints, so they read what will be emitted. A document declaring no `api_version` is not a
            // version and this moves nothing.
            ApiVersionTransformer::class,
            // Records what each operation says about the workflows it takes part in, and reconciles the
            // sequence once the whole route set has been seen. One registration each: the observation
            // rides the operation fragment, so a warm build assembles the same workflows a cold one does.
            WorkflowStepExtension::class,
            WorkflowAssembly::class,
            // Records what each operation's code proves about the links it takes part in, and joins them
            // into response `links` once the whole route set — versioned — has been seen.
            ResponseLinkFacts::class,
            ResponseLinkAssembly::class,
            // The document lints. All diagnostics-only, and all pinned to Priorities::LAST so they read
            // what will be emitted — this list's order is not what settles that, the attribute is.
            SensitiveFieldLint::class,
            MissingDescriptionLint::class,
            OperationIdStyleLint::class,
            UndocumentedTagLint::class,
            VacuousUnionLint::class,
            ExampleSchemaLint::class,
            UnpinnedRedirectLint::class,
            // Diagnostics-only too: what is wrong with the committed recordings, said once per document.
            RecordedExampleAudit::class,
            // Both a note collector and a document transformer, so it is ONE registration: a
            // `#[BodyParameter]` on a request type is unusable at a read verb and load-bearing at a
            // write one, and only the whole route set can tell which a type has.
            UnusableBodyDeclarations::class,
        ];
    }
}
