<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\LaravelActions;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Validation\DeclaredFields;
use Docuccino\Core\Extensions\Validation\RecoveredRequest;
use Docuccino\Laravel\Integrations\FormRequest\CopiedInputs;
use Docuccino\Laravel\Integrations\FormRequest\MovedInputs;
use Docuccino\Laravel\Integrations\Validation\NotInElements;
use Docuccino\Laravel\Integrations\Validation\RuleOrdering;
use Docuccino\Laravel\Integrations\Validation\RuleSetNormalizer;
use Docuccino\Laravel\Integrations\Validation\TaggedRules;

/**
 * Documents an action's request from its own `rules()` — the action-class analogue of the Form Request
 * integration. Recovers the rule set statically ({@see ActionRules}), orders it into Laravel's effect
 * sequence, and runs it through the shared chain: body verbs get a request body, read verbs get query
 * parameters. Writes at the integration layer, so docblocks and attributes still override. A key the
 * action's `prepareForValidation()` copies from a header, query value or route parameter leaves the body, as
 * a FormRequest's does ({@see CopiedInputs}).
 */
final class ActionValidationExtension implements OperationExtension
{
    public function __construct(
        private readonly ActionRules $rules = new ActionRules,
        private readonly RuleOrdering $ordering = new RuleOrdering,
        private readonly RuleSetNormalizer $normalizer = new RuleSetNormalizer([NotInElements::class, 'refusesAny']),
        private readonly RecoveredRequest $request = new RecoveredRequest,
        private readonly CopiedInputs $copied = new CopiedInputs,
    ) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Request;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $rules = $this->rules->recover($context);
        if ($rules === null || $rules->isEmpty()) {
            return;
        }

        if (RecoveredRequest::publishesVariants($context, $context->actionRef->class)) {
            $rules = TaggedRules::split($rules, $context->converter());
        }

        $normalized = $this->normalizer->normalize($rules);
        RuleSetNormalizer::report($normalized, $context, static fn (): DeclaredFields => RecoveredRequest::declaredFields($context, $context->actionRef->class), RecoveredRequest::documentsBody($context));

        $normalized = $this->copied->move($context, $this->copied->ofAction($context, $context->actionRef->class), $normalized);
        if (MovedInputs::of($context) !== []) {
            // The body may be left with nothing, and the request still validates what moved.
            $operation->declareValidatesInput();
        }

        $result = $context->validation()->convert($this->ordering->order($normalized), $context->converter());
        if ($result->isEmpty()) {
            return;
        }

        // The action class carries the rules(); its body hoists to a component named after it.
        $operation->declareValidatesInput();
        foreach ($this->request->facts($context, $result, 'laravel-actions', $context->actionRef->class) as $fact) {
            $operation->state($fact);
        }
    }
}
