<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Extensions;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Extensions\Context\MappedResponse;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\ExceptionToResponse;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Schema\ClassAnnotations;
use Docuccino\Core\Extensions\Schema\ComponentNames;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Extensions\Validation\ResponseDraftApplier;
use Docuccino\Core\Facts\ErrorName;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\ThrowDisposition;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Provenance\Source;
use Docuccino\Laravel\Exceptions\DeclaredErrorComponent;
use Docuccino\Laravel\Support\ErrorComponentDiagnostic;
use Docuccino\Laravel\Support\IgnoredResponses;
use Docuccino\Laravel\Support\SubclassAnswers;

/**
 * Turns the action's signalled exceptions into error responses (design §Errors): each runs through the
 * resolved {@see ExceptionToResponse} chain (first supports() wins) and merges in via
 * {@see ResponseDraftApplier}. Skipped when `error_responses => 'none'`.
 *
 * Also the one place `#[ErrorComponent]` on an EXCEPTION CLASS is read, so the name an application
 * declares reaches the response through the same `claimComponentName()` every producer uses
 * ({@see applyDeclarations()}). The same attribute on a RENDER METHOD is read where the call path is
 * visible, which is the engine, and claimed by the tier that built the body from it. On anything else it
 * is read by nothing, which {@see DeclaredErrorComponentsExtension} reports — from `Finalize`, so it is
 * not lost to this class's early return.
 *
 * The `#[Description]` beside it travels with the name ({@see stated()}): a shared error component is the
 * type a consumer catches, and a type publishes what it is.
 */
final class ErrorResponsesExtension implements OperationExtension
{
    public function __construct(
        private readonly SubclassAnswers $subclassAnswers,
        private readonly ResponseDraftApplier $applier = new ResponseDraftApplier,
    ) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Errors;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        if ($context->document->errorResponses === 'none') {
            return;
        }

        /** @var array<string, array<string, DeclaredErrorComponent>> $declared */
        $declared = [];
        /** @var array<string, DeclaredErrorComponent> $illegal */
        $illegal = [];

        foreach ($this->answers($context) as [$throw, $mapped]) {
            // The class that names the body is the one RENDERED: where the throw was translated, a name the
            // thrown class declares describes a body this server never sends.
            $rendered = $mapped->translated->exceptionFqcn ?? $throw->exceptionFqcn;
            if ($rendered !== $throw->exceptionFqcn) {
                $context->recordDependencyFiles(DeclarationFiles::of($rendered));
            }

            $declaration = DeclaredErrorComponent::on($rendered);
            if ($declaration !== null && ComponentNames::isLegal($declaration->name) && DeclaredErrorComponent::mayReplace($mapped->draft->componentClaim(), $mapped->draft->componentClaimIsStatusDefault())) {
                // Refused prose is reported where the name is applied to the response.
                $refused = [];
                $mapped->draft->bodyName(new ErrorName($declaration->name, description: ClassAnnotations::stated($declaration->declaredBy, $refused)));
            }
            $this->applier->apply($operation, $mapped->draft, $mapped->producer(), $this->throwSource($context, $throw));

            if ($declaration === null) {
                continue;
            }

            // A name no key could carry is not a name, so it neither claims a response nor contests one.
            // Keyed by the mistake rather than the throw, so a class signalled from two sites is one
            // report, and sorted below so what the route says never depends on which site came first.
            if (! ComponentNames::isLegal($declaration->name)) {
                $illegal[$declaration->declaredBy."\0".$declaration->name] = $declaration;

                continue;
            }

            // Two classes declaring ONE name for one status agree on what to publish, so this is no
            // contest — but they disagree on whose declaration the provenance records, and keeping
            // whichever the engine reported last would put throw order into the emitted bytes. Lowest
            // FQCN wins, which is a fact about the two classes and not about the order they arrived in.
            $winner = $declared[$mapped->draft->status][$declaration->name] ?? null;
            if ($winner === null || strcmp($declaration->declaredBy, $winner->declaredBy) < 0) {
                $declared[$mapped->draft->status][$declaration->name] = $declaration;
            }
        }

        ksort($illegal);
        foreach ($illegal as $declaration) {
            $this->reportIllegalName($context, $declaration);
        }

        $this->applyDeclarations($operation, $context, $declared);
    }

    /**
     * Each exception with what it is answered with, twice where a subclass of the class it is recorded as may be
     * thrown and a renderer answers that in its own way. One error sent in two ways at a status is one answer.
     *
     * @return list<array{ThrownException, MappedResponse}>
     */
    private function answers(RouteContext $context): array
    {
        $sent = [];
        foreach ($context->analysis()->throws as $throw) {
            // An assertion is mapped too: the application's exception handling may render it at a status of
            // its own, and only the mapping says whether it does ({@see AssertedThrows}).
            if ($throw->disposition !== ThrowDisposition::Signal && $throw->disposition !== ThrowDisposition::Assertion) {
                continue;
            }

            // Whether an exception names its own component is answered by its whole hierarchy, so the
            // hierarchy's files key this route's fragment: an attribute added to a BASE class has to
            // rebuild every route that throws a subclass, and a warm build that missed it would publish
            // a different name from a cold one.
            $context->recordDependencyFiles(DeclarationFiles::of($throw->exceptionFqcn));

            // Mapped through the ignore reader, so a status the route drops is neither published nor left
            // holding the components its body hoisted ({@see IgnoredResponses::mapThrow()}).
            $answers = [IgnoredResponses::mapThrow($context, $throw)];
            // One translated first is rendered as what it became, whichever class it was.
            if ($answers[0]?->translated === null && $this->subclassAnswers->differ($throw, $context->engine)) {
                $answers[] = IgnoredResponses::mapThrow($context, $throw->exactly());
            }

            foreach (array_filter($answers) as $mapped) {
                foreach ($sent as [$other, $answered]) {
                    if ($answered->draft->status === $mapped->draft->status && self::isOneError($throw, $other)) {
                        $answered->draft->orSends($mapped->draft);

                        continue 2;
                    }
                }
                $sent[] = [$throw, $mapped];
            }
        }

        return $sent;
    }

    /** Whether one statement throws both, as a class or a subclass of it: `abort($gone ? 404 : 403)` does. */
    private static function isOneError(ThrownException $a, ThrownException $b): bool
    {
        return $a === $b || ($a->callChain !== [] && $a->callChain == $b->callChain
            && (is_a($a->exceptionFqcn, $b->exceptionFqcn, true) || is_a($b->exceptionFqcn, $a->exceptionFqcn, true)));
    }

    /**
     * Publish each declared name on the response its exception produced, where the response is one a
     * class-level declaration may still name at all. Two exceptions declaring DIFFERENT names for one
     * such status describe one response that can only carry one name, so neither takes it
     * ({@see reportContest()}).
     *
     * @param  array<string, array<string, DeclaredErrorComponent>>  $declared  status → declared name → its declaration
     */
    private function applyDeclarations(OperationDraft $operation, RouteContext $context, array $declared): void
    {
        foreach ($declared as $key => $declarations) {
            $status = (string) $key;
            $response = $operation->responseAt($status);

            // A response that is a reference states no body of its own, so it is not this operation's to
            // name — the component it points at was named where it was defined. What a declaration may
            // take from a body it CAN name: {@see DeclaredErrorComponent::mayReplace()}. Asked before the
            // contest, because a response a producer already named — a mapper, or a render method that
            // named the body it built — was never one these declarations could win, so there is nothing
            // for the author to reconcile and nothing to report.
            if ($response === null || $response->resolvedField('$ref') !== null
                || ! DeclaredErrorComponent::mayReplace($response->componentClaim(), $response->componentClaimIsStatusDefault())
            ) {
                continue;
            }

            if (count($declarations) > 1) {
                $this->reportContest($context, $status, $declarations);

                continue;
            }

            // Exactly one, since a status only appears here once something declared for it.
            foreach ($declarations as $declaration) {
                $operation->answer($status, fn (ResponseDraft $response) => $response->claimComponentName(
                    $declaration->name,
                    Contribution::attribute($this->declarationSource($context, $declaration)),
                    description: $this->stated($context, $declaration),
                ));
            }
        }
    }

    /**
     * What the winning declaration says the error it named IS — the `#[Description]` on the class that
     * declared the NAME, and on no other.
     *
     * The component is deduped by body and named for a cause, so its sentence has to come from that same
     * cause or it describes a different error under this one's name. Only the declaring class is that
     * cause: walking for a sentence of its own would let a base's prose about `ApiFailure` describe the
     * `PolicyRefused` a subclass renamed, and reading the thrown class's would describe a name it did not
     * choose. The price is an inherited name whose subclass restates it and states no prose of its own,
     * which publishes none — and there is deliberately no diagnostic for it, because a base describing
     * the error IT names while subclasses name their own is correct and would be reported at every throw.
     *
     * The prose itself goes through {@see ClassAnnotations::stated()}, the reader every other schema
     * description goes through, so a `file:`, a `request:` or a both-and-neither declaration is refused
     * here on identical terms. Its refusals are reported on this route's fragment, so a warm build
     * repeats them.
     */
    private function stated(RouteContext $context, DeclaredErrorComponent $declaration): ?string
    {
        $diagnostics = [];
        $text = ClassAnnotations::stated($declaration->declaredBy, $diagnostics);

        // Re-sited rather than re-worded: the reader's sentence is the one every schema description
        // refuses with, and what it cannot know is which file it was written in or which route asked.
        foreach ($diagnostics as $diagnostic) {
            $context->components->addDiagnostic(new Diagnostic(
                severity: $diagnostic->severity,
                code: $diagnostic->code,
                message: $diagnostic->message,
                source: $this->declarationSource($context, $declaration),
                routeSignature: $context->route->signature(),
                help: $diagnostic->help,
            ));
        }

        return $text;
    }

    /** Where the winning `#[ErrorComponent]` was written — the class that declared it, not the throw site. */
    private function declarationSource(RouteContext $context, DeclaredErrorComponent $declaration): ?Source
    {
        return $context->sourceAt(
            new SourceLocation($declaration->file ?? '', $declaration->line),
            $declaration->declaredBy,
        );
    }

    /**
     * One warning per class that declared a name no `$ref` could point at. `claimComponentName()` drops
     * such a name at the write and says nothing, which leaves the author of the attribute with a line of
     * code that does nothing and no reason why — so the adapter, which unlike a draft has somewhere to
     * say it, catches it where it reads it and names the class, the file and the name it read. The report
     * itself is {@see ErrorComponentDiagnostic}'s: the render-method reader says the same thing.
     */
    private function reportIllegalName(RouteContext $context, DeclaredErrorComponent $declaration): void
    {
        $context->components->addDiagnostic(ErrorComponentDiagnostic::illegalName(
            $declaration->declaredBy,
            $declaration->name,
            $this->declarationSource($context, $declaration),
            $context->route->signature(),
        ));
    }

    /**
     * One warning per status two declarations disagree over. Handing the response to whichever exception
     * the engine reported first would make the published name — a generated client's type name — a
     * function of encounter order, so the status keeps its default name and the author is told which two
     * classes to reconcile.
     *
     * @param  array<string, DeclaredErrorComponent>  $declarations
     */
    private function reportContest(RouteContext $context, string $status, array $declarations): void
    {
        ksort($declarations);

        $claims = [];
        foreach ($declarations as $name => $declaration) {
            $claims[] = sprintf('%s names it "%s"', $declaration->declaredBy, $name);
        }

        $context->components->addDiagnostic(new Diagnostic(
            severity: Severity::Warning,
            code: 'attribute.error-component-contested',
            message: sprintf(
                'Exceptions this action signals declare different component names for its %s response (%s), which can carry only one, so the default name stands.',
                $status,
                implode('; ', $claims),
            ),
            source: $context->actionSource(),
            routeSignature: $context->route->signature(),
            help: sprintf(
                'One response carries one name. Keep #[ErrorComponent] on the exception the %s response really is and drop it from the others, or document the errors under statuses of their own. Where the bodies genuinely differ, register an ExceptionToResponse that builds and names each one.',
                $status,
            ),
        ));
    }

    /**
     * Where this response came from: the site the `throw` is written at — the LAST call-chain frame —
     * named by the exception it raises, and the action where the engine had no usable location, so a
     * throw carries a source just like a synthesized one, never none.
     *
     * Both halves answer the reader's question rather than the build's. The LAST frame because the first
     * is the action, which the operation already names: a trail pointing there says where the operation
     * is, not where its status came from — and the deepest frame is the site the engine's own notice
     * names, which the two were documented to agree on and did not. The EXCEPTION as the symbol because
     * it is the identifier nothing else on the screen carries: the method is readable off the file and
     * line, and which class the response is about is not guessable at all.
     */
    private function throwSource(RouteContext $context, ThrownException $throw): ?Source
    {
        $frame = $throw->callChain === [] ? null : $throw->callChain[count($throw->callChain) - 1];
        if ($frame !== null && $frame->location->file !== '') {
            return $context->sourceAt($frame->location, $throw->exceptionFqcn);
        }

        return $context->actionSource();
    }
}
