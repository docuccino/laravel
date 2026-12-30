<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\FormRequest;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\OperationContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Validation\RuleSet;
use Docuccino\Core\Extensions\Validation\ValidationRule;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Laravel\Integrations\Validation\RuleOrdering;
use Docuccino\Laravel\Support\HeaderNames;

/**
 * Publishes a FormRequest's rules for a key it copies from a header or a query value
 * ({@see MovedInputs}) on that header or query parameter, the part of the request they actually validate.
 * It is required where they refuse a null: the copied key is always present, null when the part was not sent.
 *
 * A header is only ever enriched, never minted: it runs after the request-header reads have published
 * every header the code may publish, so one they withheld — a transport header, an apiKey scheme's, the
 * API version header — stays withheld, and one declared under another case is found under that case. Its
 * body field still left: `merge()` overwrote it, so publishing it would tell a client to send a field the
 * server never reads. The rules outrank a bare read at the same layer and every declaration outranks them.
 */
#[ExtensionOrder(priority: Priorities::LAST - 1)]
final class CopiedInputParameters implements OperationExtension
{
    /** Presence is settled by whether the rules refuse a null, so these say nothing about the parameter's schema. */
    private const PRESENCE = ['filled', 'nullable', 'present', 'required', 'sometimes'];

    public function __construct(
        private readonly RuleOrdering $ordering = new RuleOrdering,
    ) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Security;
    }

    public function handle(OperationDraft $operation, OperationContext $context): void
    {
        // Exactly what the body gave up: a rule reaches a parameter here only by having left the body.
        foreach (MovedInputs::of($context) as $key => $moved) {
            $name = match ($moved['in']) {
                MovedInputs::HEADER => $this->publishedHeader($operation, $moved['name']),
                MovedInputs::QUERY => $moved['name'],
                // The route already states its own parameter; the copy only had to leave the body.
                default => null,
            };

            if ($name !== null) {
                $operation->state(ParameterFact::ofSchema(
                    $moved['in'],
                    $name,
                    $this->schema($context, (string) $key, $moved['rules']),
                    $moved['rejectsNull'],
                    Contribution::integration('form-request', $context->actionSource(), specificity: 1),
                ));
            }
        }
    }

    /**
     * @param  list<ValidationRule>  $rules
     * @return array<array-key, mixed>
     */
    private function schema(OperationContext $context, string $key, array $rules): array
    {
        $shape = array_values(array_filter($rules, static fn (ValidationRule $rule): bool => ! in_array($rule->name, self::PRESENCE, true)));
        $field = null;
        if ($shape !== []) {
            $result = $context->validation()->convert($this->ordering->order(new RuleSet([$key => $shape])), $context->converter());
            foreach ($result->diagnostics as $diagnostic) {
                $context->components()->addDiagnostic($diagnostic);
            }

            $properties = $result->schema['properties'] ?? null;
            $field = is_array($properties) ? ($properties[$key] ?? null) : null;
        }

        // Every value a header or query string carries is a string on the wire.
        return (is_array($field) ? $field : []) + ['type' => 'string'];
    }

    /** The name this header is already published by, in whatever case it was written. */
    private function publishedHeader(OperationDraft $operation, string $name): ?string
    {
        $lookup = HeaderNames::lookupKey($name);

        foreach ($operation->parameterKeys() as $key) {
            if (str_starts_with($key, 'header:') && HeaderNames::lookupKey(substr($key, strlen('header:'))) === $lookup) {
                return substr($key, strlen('header:'));
            }
        }

        return null;
    }
}
