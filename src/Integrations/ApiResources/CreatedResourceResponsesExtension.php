<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\ApiResources;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\NeverT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Support\ReasonPhrase;
use Docuccino\Laravel\Integrations\Eloquent\EloquentModelReflector;
use Docuccino\Laravel\Integrations\Support\ParsedClassFile;
use Docuccino\Laravel\Support\FrameworkClasses;
use Docuccino\Laravel\Support\IgnoredResponses;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Answers a returned resource or model with the status Laravel gives it ({@see CreatedResourceVisitor}): 201
 * where the action certainly just stored its model, 200 where nothing it reaches stores one, and both
 * otherwise. Runs LATE, so the inferred 200 is there to move or to keep, and yields to a 201 the action states.
 *
 * A route that drops its 201 ({@see IgnoredResponses}) yields the same way, retraction included. The
 * re-home is ONE finding — this operation answers 201, not 200 — so declining to publish it is declining
 * the whole of it; taking the 200 away as well would drop a status the attribute never named, and leave
 * the component inference hoisted for it reachable from nothing.
 */
#[ExtensionOrder(priority: Priorities::LATE)]
final class CreatedResourceResponsesExtension implements OperationExtension
{
    public function phase(): OperationPhase
    {
        return OperationPhase::Responses;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        if (! $operation->hasResponse('200') || $operation->hasResponse('201')) {
            return;
        }
        [$rendered, $remains] = self::rendered($context);
        if ($rendered === []) {
            return;
        }

        $action = $context->actionRef;
        $method = $action->class !== null && method_exists($action->class, $action->method) ? new ReflectionMethod($action->class, $action->method) : null;
        // The container builds a model no route parameter names, and hands it over unsaved.
        $made = [];
        foreach ($method?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin() && $parameter->getAttributes() === []
                && array_intersect([$parameter->getName(), Str::snake($parameter->getName())], $context->pathParameters()) === []
                && EloquentModelReflector::isModel($type->getName())) {
                $made[] = $type->getName();
            }
        }
        $visitor = new CreatedResourceVisitor($method === null ? [] : ParsedClassFile::declarationOf($method)->stmts ?? [], $method?->getFileName() ?: null, $made);
        $context->trace($visitor);

        $created = [];
        foreach ($rendered as $type) {
            $certain = $visitor->certain($type->fqcn);
            if ($certain || $visitor->possible($type->fqcn, ! in_array($context->httpMethod(), ['get', 'head'], true))) {
                $created[] = $type;
            }
            $remains = $remains || ! $certain;
        }
        foreach ($visitor->consulted() as $model) {
            $context->recordDependencyFiles(DeclarationFiles::of($model));
        }
        if ($created === []) {
            return;
        }

        // Below the check, not above it: consulting the attribute is a producer saying "I am about to
        // write this", and the record it leaves is read as exactly that. Asking earlier would credit
        // the declaration on every single-resource action that carries one, whether or not the re-home
        // was ever going to happen — and the credit silences the report that this one dropped nothing.
        // The trace it now runs first is the price of asking the question truthfully.
        if (IgnoredResponses::drops($context, '201')) {
            return;
        }

        $mediaType = $operation->responseAt('200')?->primaryMediaType() ?: 'application/json';
        $result = $context->converter()->toSchema(UnionT::of($created));
        $by = Contribution::integration('api-resources', $context->actionSource());

        $operation->answer('201', static function (ResponseDraft $response) use ($result, $mediaType, $by): void {
            $response->setDescription(ReasonPhrase::of(201), $by);
            foreach ($result->schema as $keyword => $value) {
                $response->content($mediaType)->set($keyword, $value, $by);
            }
        });
        if (! $remains) {
            $operation->removeResponse('200');
        }
    }

    /**
     * The resources and models the action's returns answer with, collections aside, and whether some return
     * answers 200 with something else. A resource the framework renders through `->response()` is the same
     * return: its status is still the resource's to decide, until a chain like `->setStatusCode()` states one.
     *
     * @return array{list<ClassT>, bool}
     */
    private static function rendered(RouteContext $context): array
    {
        $rendered = [];
        $others = false;
        foreach ($context->analysis()->returns as $return) {
            $status = $return->type instanceof ClassT && FrameworkClasses::isResponse($return->type->fqcn) ? $return->type->typeArgs[1] ?? null : null;
            if ($return->type instanceof NeverT || ($status instanceof LiteralT && $status->value !== 200)) {
                continue;
            }
            $type = FrameworkClasses::selfRendered($return->type);
            foreach ($type instanceof UnionT ? $type->members : [$type] as $member) {
                if ($member instanceof ClassT && (EloquentModelReflector::isModel($member->fqcn)
                    || (ResourceReflector::isResource($member->fqcn) && ! ResourceReflector::isAnonymousCollection($member->fqcn)))) {
                    $rendered[$member->fqcn] ??= $member;
                } else {
                    $others = true;
                }
            }
        }

        return [array_values($rendered), $others];
    }
}
