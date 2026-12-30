<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Webhooks;

use Docuccino\Attributes\DeprecatedOperation;
use Docuccino\Attributes\Group;
use Docuccino\Attributes\Internal;
use Docuccino\Attributes\Response;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Draft\DeprecationNote;
use Docuccino\Core\Draft\DescriptionAppender;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Contracts\TypeSchemaConverter;
use Docuccino\Core\Facts\BodyFact;
use Docuccino\Core\Facts\OperationFact;
use Docuccino\Core\Facts\ResponseFact;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Provenance\Source;
use Docuccino\Core\Support\ReasonPhrase;
use Docuccino\Core\TypeGrammar\DeclaredTypeParser;

/**
 * Turns one {@see WebhookDeclaration} into the operation published under `webhooks`: the delivered
 * body as the request body, an acknowledgement response, and the class's docblock and attributes on
 * top.
 *
 * The body is the annotated class read through the ordinary type machinery, so a webhook payload is
 * documented by whatever already documents that class — a Data object, a resource, a plain DTO.
 *
 * @internal
 */
final readonly class WebhookOperationBuilder
{
    /** What a receiver answers when it accepted the delivery, absent a `#[Response]` saying otherwise. */
    private const ACK_STATUS = '200';

    public function __construct(
        private DeclaredTypeParser $types,
    ) {}

    /**
     * States what is known of the webhook on `$operation`, which nothing has written to.
     *
     * @param  list<Diagnostic>  $diagnostics
     */
    public function build(
        OperationDraft $operation,
        WebhookDeclaration $webhook,
        DocumentConfig $document,
        TypeSchemaConverter $converter,
        ?Source $source,
        array &$diagnostics,
    ): void {
        $attribute = Contribution::attribute($source);
        // Unqualified class names in a type string resolve against the webhook file's own imports, so
        // an author writes the name they already wrote in that file.
        $types = $this->types->forFile($webhook->files[0] ?? null);

        // Both spellings of "deprecated" read here exactly as they do on a route operation: the flag from
        // either, the reason as a description paragraph, the attribute outranking the docblock.
        $attributeReason = DeprecationNote::paragraph($webhook->attributes->first(DeprecatedOperation::class)?->reason);
        $docblockReason = DeprecationNote::paragraph($webhook->deprecationReason);

        $described = new OperationFact(
            Contribution::docblock($source),
            summary: $webhook->summary,
            description: $attributeReason === null && $docblockReason !== null
                ? DescriptionAppender::joined($webhook->description, $docblockReason)
                : $webhook->description,
            deprecated: $webhook->deprecated ? true : null,
        );
        $tags = $this->tags($webhook, $document);
        $declared = new OperationFact(
            $attribute,
            description: $attributeReason === null ? null : DescriptionAppender::joined($described->description, $attributeReason),
            tags: $tags === [] ? null : $tags,
            deprecated: $webhook->attributes->has(DeprecatedOperation::class) ? true : null,
            internal: $webhook->attributes->has(Internal::class) ? true : null,
        );

        foreach ([new OperationFact(Contribution::fallback($source), operationId: $webhook->name), $described, $declared] as $fact) {
            if (! $fact->saysNothing()) {
                $operation->state($fact);
            }
        }

        $this->applyBody($operation, $webhook, $converter, $types, $source, $diagnostics);
        $this->applyResponses($operation, $webhook, $converter, $types, $source);
    }

    /**
     * The delivered payload, read through the ordinary type machinery.
     *
     * @param  list<Diagnostic>  $diagnostics
     */
    private function applyBody(
        OperationDraft $operation,
        WebhookDeclaration $webhook,
        TypeSchemaConverter $converter,
        DeclaredTypeParser $types,
        ?Source $source,
        array &$diagnostics,
    ): void {
        $type = $types->parseDeclared($webhook->payload);

        if ($type instanceof UnknownT) {
            $diagnostics[] = new Diagnostic(
                severity: Severity::Warning,
                code: 'webhook.payload-unresolved',
                message: sprintf(
                    'The webhook "%s" names the payload type "%s", which resolves to no shape — the body recovered for it is an unconstrained object.',
                    $webhook->name,
                    $webhook->payload,
                ),
                source: $source,
                routeSignature: $webhook->signature(),
                help: 'Name a class or an array shape the payload is built from, or drop the payload argument to document the annotated class itself.',
            );
        }

        $operation->state(new BodyFact($converter->toSchema($type)->schema, [$webhook->mediaType], true, Contribution::attribute($source)));
    }

    /**
     * The receiver's side of the contract: what it is expected to answer. One acknowledgement by
     * default, and `#[Response]` on the webhook class documents any other status the sender acts on.
     */
    private function applyResponses(
        OperationDraft $operation,
        WebhookDeclaration $webhook,
        TypeSchemaConverter $converter,
        DeclaredTypeParser $types,
        ?Source $source,
    ): void {
        $operation->state(new ResponseFact(self::ACK_STATUS, Contribution::fallback($source), description: 'Delivery accepted.'));

        foreach ($webhook->attributes->all(Response::class) as $declared) {
            $status = (string) $declared->status;
            $operation->state(new ResponseFact($status, Contribution::fallback($source), description: ReasonPhrase::of($declared->status)));

            $schema = $declared->type === null || $operation->response($status)->isBodyless()
                ? null
                : $converter->toSchema($types->parseDeclared($declared->type))->schema;
            $operation->state(new ResponseFact(
                $status,
                Contribution::attribute($source),
                description: $declared->description,
                mediaType: $schema === null ? null : $declared->mediaType ?? Response::DEFAULT_MEDIA_TYPE,
                schema: $schema,
                isWhole: $schema !== null,
            ));
        }
    }

    /**
     * `#[Group]` only. A webhook has no controller, so the document's default tag strategy — which is
     * about controller names — has nothing to derive a tag from.
     *
     * @return list<string>
     */
    private function tags(WebhookDeclaration $webhook, DocumentConfig $document): array
    {
        $tags = [];

        foreach ($webhook->attributes->all(Group::class) as $group) {
            $mapped = $document->mapTag($group->name);
            if (! in_array($mapped, $tags, true)) {
                $tags[] = $mapped;
            }
        }

        return $tags;
    }
}
