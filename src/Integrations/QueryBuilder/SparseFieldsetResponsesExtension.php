<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\QueryBuilder;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Extensions\Schema\SchemaIdentity;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Integrations\Eloquent\EloquentModelReflector;
use Docuccino\Laravel\Integrations\Support\PageComponent;

/**
 * A route that takes a sparse fieldset sends a model with only the columns asked for, so none of its members
 * is required there. The model is published a second time for such routes, as `ArticleSparse`: the component
 * other routes share still says what they send. A page of the model follows it, and so do the models below it where
 * their columns can be chosen too, as `ArticleSparseWithRelations`.
 */
#[ExtensionOrder(priority: Priorities::LAST)]
final class SparseFieldsetResponsesExtension implements OperationExtension
{
    /** Outranks the integration that wrote the body, and nothing above that layer. */
    private const int SPECIFICITY = 1;

    /** @var array<string, true> the components being made */
    private array $building = [];

    public function phase(): OperationPhase
    {
        return OperationPhase::Responses;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $chosen = SparseFieldsets::recorded($context);
        if ($chosen === null) {
            return;
        }

        $id = $chosen->model === null ? null : SchemaIdentity::publishedId($chosen->model);
        foreach ($operation->responseStatuses() as $status) {
            $standing = str_starts_with($status, '2') ? $operation->responseAt($status) : null;
            $mediaType = $standing?->primaryMediaType() ?? '';
            $body = $standing?->body($mediaType) ?? [];
            unset($body['x-docuccino']);
            $sparse = $this->sparse($body, $id, $chosen->related, $context->components);
            if ($sparse !== $body) {
                $by = Contribution::integration('query-builder', $context->actionSource(), specificity: self::SPECIFICITY);
                $operation->answer($status, static fn (ResponseDraft $response) => $response->content($mediaType)->declareShape($sparse, $by));
            }
        }
    }

    /**
     * `$node` with every reference to the model of `$id`, or to a page of it, made to its sparse form. Without an
     * `$id`, every reference to a model.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function sparse(array $node, ?string $id, bool $related, ComponentRegistry $components): array
    {
        return $components->withSchemaReferences($node, fn (string $name): string => $this->reference($name, $id, $related, $components));
    }

    /** The name of the component that says what this route sends of the one named. */
    private function reference(string $name, ?string $id, bool $related, ComponentRegistry $components): string
    {
        $body = $components->schemas()[$name] ?? null;
        [$of, $facet] = [...explode('#', $components->schemaIds()[$name] ?? '', 2), ''];
        // Only what a model sends has members a query chooses, not a request's shape of it.
        if ($body === null || ($id === null ? ! self::mayBeModel($of) : $of !== $id) || ($facet !== '' && ! PageComponent::isPage($facet))) {
            return $name;
        }
        if ($facet === '' && ! isset($body['properties'])) {
            return $name;
        }

        $sparseId = $of.'#'.ComponentRegistry::SPARSE.($related ? 'WithRelations' : '').ucfirst($facet);
        // Reserved first, for a model related to itself.
        $reserved = $components->reserveSchemaName($components->schemaBases()[$name] ?? $name, $sparseId);
        if (isset($components->schemas()[$reserved]) || isset($this->building[$sparseId])) {
            return $reserved;
        }

        $this->building[$sparseId] = true;
        try {
            if ($facet !== '') {
                $body = $this->sparse($body, $of, $related, $components);
            } else {
                unset($body['required']);
                $body = $related ? $this->sparse($body, null, true, $components) : $body;
            }
        } finally {
            unset($this->building[$sparseId]);
        }

        return $components->registerSchema($reserved, $body, $sparseId);
    }

    /** An identity that names no class is a `#[SchemaId]`, which a model may have. */
    private static function mayBeModel(string $of): bool
    {
        return $of !== '' && (EloquentModelReflector::isModel($of) || DeclarationFiles::reflect($of) === null);
    }
}
