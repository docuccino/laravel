<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Extensions;

use Docuccino\Attributes\Response;
use Docuccino\Attributes\ResponseHeader;
use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Contracts\PayloadMediaTypeResolver;
use Docuccino\Core\Extensions\Contracts\ResponseAnalysisTarget;
use Docuccino\Core\Extensions\Contracts\ResponseStatusResolver;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\NeverT;
use Docuccino\Core\Inference\DType\PayloadStatusT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\DType\VoidT;
use Docuccino\Core\Inference\ReturnSite;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\StatusCodes;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Provenance\Source;
use Docuccino\Core\Support\ReasonPhrase;
use Docuccino\Laravel\Support\BinaryRepresentation;
use Docuccino\Laravel\Support\FrameworkClasses;
use Docuccino\Laravel\Support\IgnoredResponses;

/**
 * Infers the success response(s) from the action's return paths (design §5): each return type is
 * unwrapped to a `(status, payload)` pair and grouped by status, so return paths with different
 * statuses become different responses. A `JsonResponse<TPayload, TStatus>` contributes its payload
 * shape (never a generic `{type: object}`) under every status it folds to — an `int` literal, each
 * member of a union of them, the framework's 200 where no status was passed, and `default` for a status
 * stated but unreadable ({@see statusesOf()}); `noContent()` arrives as `JsonResponse<void, 204>`; bare `void`/`never`
 * contributes nothing; and an unparameterised framework response gets only what the class itself
 * proves, plus — for a file or streamed body — what the call that built it proves
 * ({@see frameworkResponse()}).
 *
 * Being a built-in, it imports no integration: the three integration-aware decisions arrive through
 * gated context chains ({@see ResponseAnalysisTarget} redirects the analysed method,
 * {@see ResponseStatusResolver} re-homes a bare Data return's status,
 * {@see PayloadMediaTypeResolver} classifies the media type), so a disabled integration cannot shape
 * the success response. A redirect carries its own provenance producer.
 */
#[ExtensionOrder(priority: Priorities::EARLY)]
final class InferredResponsesExtension implements OperationExtension
{
    private const DEFAULT_STATUS = '200';

    /**
     * The OAS range key a redirect documents under where no status was read for it: the call passes one
     * nothing can read, or the redirect was made where the engine can't follow, and `RedirectResponse` takes
     * any 3xx. A status the call states, and the 302 Laravel sends where it states none, arrive read and are
     * published as themselves ({@see frameworkResponse()}).
     * Whether it is still there once every layer has spoken belongs to the document lint of the same name, not here: an
     * attribute retires it ({@see OperationDraft::supersedeStatusRange()}), and a diagnostic raised from
     * this side would tell an author who pinned the code to pin it again.
     */
    private const REDIRECT_STATUS = '3XX';

    /**
     * Every redirect sets `Location`; that much the response class itself proves. `required`, because a
     * redirect cannot exist without it — Symfony's RedirectResponse refuses an empty URL and sets the
     * header from it in the constructor — so the return TYPE alone carries the claim and no call site has
     * to be recovered for it to hold, which is why this one is strict and the `Content-Disposition` of
     * {@see dispositionHeader()} is not.
     */
    private const LOCATION_HEADER = [
        'Location' => [
            'description' => 'The URL to follow.',
            'required' => true,
            'schema' => ['type' => 'string', 'format' => 'uri-reference'],
        ],
    ];

    /**
     * What the two keys no RFC names are described as; a code is described by its own reason phrase
     * ({@see ReasonPhrase}).
     *
     * @var array<string, string>
     */
    private const KEY_DESCRIPTIONS = [
        self::REDIRECT_STATUS => 'Redirect',
        OperationDraft::UNREAD_STATUS => 'Any status',
    ];

    public function phase(): OperationPhase
    {
        return OperationPhase::Responses;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        [$analysis, $producer] = $this->responseAnalysis($context);

        $this->document($operation, $context, $analysis->returns, $producer, $context->actionLabel());
    }

    /**
     * Documents each return path as the response it is sent as. Also asked for responses the framework sends
     * from outside the action — a form request's own answer to a request it refuses — so they read alike.
     *
     * @param  list<ReturnSite>  $returns
     * @param  string  $label  what the notices name as sending them
     */
    public function document(OperationDraft $operation, RouteContext $context, array $returns, ?string $producer, string $label): void
    {
        $fileCalls = $this->fileResponseCalls($returns, $context);

        /** @var array<string, array{payloads: list<array{DType, ?string}>, location: ?SourceLocation, empty: bool, headers: ?array<string, mixed>, bodies: array<string, array<string, mixed>>}> $byStatus */
        $byStatus = [];

        /** @var array<string, list<string>> $unrecovered */
        $unrecovered = [];

        $unread = false;

        foreach ($returns as $return) {
            [$statuses, $payload, $empty, $headers, $bodies, $mediaType] = $this->unwrap($return->type, $fileCalls);
            $unread = $unread || $statuses === [OperationDraft::UNREAD_STATUS];

            // Every status the class landed on, not just the first: two return paths of one bare
            // JsonResponse are two responses the document cannot describe, and a declaration at one of
            // them settles that one.
            $bare = $this->unrecoveredResponse($return->type, $bodies, $fileCalls);
            foreach ($bare === null ? [] : $statuses as $status) {
                if (! in_array($status, $unrecovered[$bare] ?? [], true)) {
                    $unrecovered[$bare][] = $status;
                }
            }

            // A bare void/never return (no JsonResponse wrapper) documents nothing.
            if ($payload === null && ! $empty && $bodies === []) {
                continue;
            }

            // One status per code the return can be sent with: `$ok ? 200 : 503` is two responses carrying
            // the same body, exactly as the same endpoint written as two returns is.
            foreach ($statuses as $status) {
                foreach ($this->placeReturn($status, $payload, $return->type, $context) as [$placedStatus, $placedPayload]) {
                    $bucket = $byStatus[$placedStatus] ??= ['payloads' => [], 'location' => null, 'empty' => false, 'headers' => null, 'bodies' => []];
                    $bucket['location'] ??= $return->location;
                    if ($placedPayload !== null) {
                        $bucket['payloads'][] = [$placedPayload, $mediaType];
                    }
                    $bucket['empty'] = $bucket['empty'] || ($placedPayload === null && $empty);
                    $bucket['headers'] ??= $headers;
                    $bucket['bodies'] = [...$bucket['bodies'], ...$bodies];
                    $byStatus[$placedStatus] = $bucket;
                }
            }
        }

        $this->reportUnrecovered($context, $unrecovered, $label);
        if ($unread) {
            $this->reportUnreadStatus($context, $label);
        }

        if ($byStatus === []) {
            return;
        }

        // Deterministic response order regardless of return-path scheduling.
        ksort($byStatus);

        foreach ($byStatus as $status => $bucket) {
            // PHP coerced the '200' key to int; the draft API and reason table want the string back.
            $status = (string) $status;

            // Asked here rather than at the top, because the status a return path lands on is only known
            // once the resolver chain has placed it — and asked BEFORE emit(), because emit() converts the
            // payload, which is where a body hoists ({@see IgnoredResponses}).
            if (IgnoredResponses::drops($context, $status)) {
                continue;
            }

            $this->emit($operation, $context, $status, $bucket['payloads'], $bucket['location'], $producer, $bucket['headers'], $bucket['bodies']);
        }
    }

    /**
     * One diagnostic per framework response class whose body the document still cannot describe. The
     * degradation is unavoidable, but silence isn't — a body-less response otherwise reads as a
     * deliberate empty one. A streamed body loses its media type rather than its shape, so it gets the
     * advice that actually fixes it.
     *
     * Unlike the redirect range, this is not a question the finished document can answer: a framework
     * response the analyzer got nothing from is documented as no body at all, which reads exactly like a
     * deliberately empty one. So the one extra fact needed — did the author name the body themselves —
     * is read here ({@see named()}), rather than the notice firing at somebody who did.
     *
     * @param  array<string, list<string>>  $fqcns  the unrecovered response class → every status it landed on
     */
    private function reportUnrecovered(RouteContext $context, array $fqcns, string $label): void
    {
        foreach ($fqcns as $fqcn => $statuses) {
            // The streamed JSON response is the exception: it names its own media type, so what it is
            // missing is the SHAPE, and the payload advice is the one that fixes it.
            $streamed = (FrameworkClasses::isStreamed($fqcn) || FrameworkClasses::isBinaryFile($fqcn))
                && ! FrameworkClasses::isStreamedJson($fqcn);

            if ($this->named($context, $statuses, $streamed)) {
                continue;
            }

            $context->components->addDiagnostic(new Diagnostic(
                severity: Severity::Info,
                code: 'inferred-response.payload-unrecoverable',
                message: sprintf(
                    $streamed
                        ? '%s returns a bare %s, and nothing at the call site names the media type it streams, so the body is documented as any media type at all.'
                        : '%s returns a bare %s, so nothing names the response body and its shape could not be recovered.',
                    $label,
                    $fqcn,
                ),
                routeSignature: $context->route->signature(),
                help: $streamed
                    ? 'Name the type where the response is built (response()->stream($callback, 200, [\'Content-Type\' => \'text/csv\'])), or declare the body and its media type together with #[Response(type: YourPayload::class, mediaType: \'text/csv\')] — mediaType alone documents nothing to put under it.'
                    : 'Build the payload where the analyzer can see it (return response()->json($payload) from the action itself rather than handing back a collaborator\'s response), or declare the body with #[Response(type: YourPayload::class)].',
            ));
        }
    }

    /**
     * A status the code states and nothing could read. Its body is published under `default`, which is
     * true and says nothing a client can branch on, so the author is told — exactly while the stand-in
     * survives: a declaration that retires it ({@see OperationDraft::retiresUnreadStatus()}), a
     * `#[Response]` or a `#[ResponseHeader]` alike, has already said what the notice would ask for.
     */
    private function reportUnreadStatus(RouteContext $context, string $label): void
    {
        foreach ([...$context->attributes->all(Response::class), ...$context->attributes->all(ResponseHeader::class)] as $declared) {
            if (OperationDraft::retiresUnreadStatus((string) $declared->status)) {
                return;
            }
        }

        $context->components->addDiagnostic(new Diagnostic(
            severity: Severity::Info,
            code: 'inferred-response.status-unread',
            message: sprintf(
                '%s sets a response status the analyzer could not read, so its body is documented under `default` (any status) rather than under a code it may never send.',
                $label,
            ),
            routeSignature: $context->route->signature(),
            help: 'Name each status it can send with #[Response(status: …)] — the inferred body moves onto every status you name below 400 — or pass the status as a literal, a constant, or a choice between them ($ok ? 200 : 503).',
        ));
    }

    /**
     * Whether the author has already said what these statuses carry — ALL of them. A declaration settles
     * the status it names and no other, so a class that reached two statuses is only silenced by two.
     *
     * @param  list<string>  $statuses
     */
    private function named(RouteContext $context, array $statuses, bool $streamed): bool
    {
        foreach ($statuses as $status) {
            if (! $this->namedAt($context, $status, $streamed)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether one status is settled: a `#[Response]` naming a body type for it, or an `#[IgnoreResponse]`
     * saying the response is not real. Both run a layer above this one and settle exactly the fact the
     * diagnostic reports missing, so firing anyway would ask for a declaration that is already there. A
     * `#[Response]` with no `type:` is not one of them: it names a status and leaves the body as
     * unrecovered as it found it.
     *
     * A streamed body is missing its MEDIA TYPE rather than its shape, so there the declaration has to
     * name one as well — `mediaType:` left unwritten is the JSON default, which is not a statement about
     * what the stream sends, and the notice says exactly that.
     */
    private function namedAt(RouteContext $context, string $status, bool $streamed): bool
    {
        if (IgnoredResponses::drops($context, $status)) {
            return true;
        }

        foreach ($context->attributes->all(Response::class) as $declared) {
            // The unread-status stand-in is settled by any success-class status it hands its body to
            // ({@see OperationDraft::supersedeStatusRange()}), since none of them is named `default`.
            $settles = $status === OperationDraft::UNREAD_STATUS
                ? OperationDraft::retiresUnreadStatus((string) $declared->status)
                : (string) $declared->status === $status;
            if ($declared->type === null || ! $settles) {
                continue;
            }

            if (! $streamed || $declared->mediaType !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The file/stream factory calls this action makes, or null when no return path is one of those
     * responses. Traced once per route and only when it can pay for itself: the return TYPE is the same
     * `BinaryFileResponse` for a download and for an inline file, so the call site is the only place the
     * difference — and the media type — is written down. Tracing through the context records the walk's
     * files, so a warm build reports what a cold one did.
     *
     * @param  list<ReturnSite>  $returns
     */
    private function fileResponseCalls(array $returns, RouteContext $context): ?FileResponseVisitor
    {
        foreach ($returns as $return) {
            $type = $return->type;
            if ($type instanceof ClassT && (FrameworkClasses::isBinaryFile($type->fqcn) || FrameworkClasses::isStreamed($type->fqcn))) {
                $context->trace($visitor = new FileResponseVisitor);

                return $visitor;
            }
        }

        return null;
    }

    /**
     * Place a return into `(status, payload)` bucket(s) — normally just the unwrapped pair. A Data return
     * rendering itself can override `calculateResponseStatus()` and re-home its body off 200, possibly to
     * several statuses (a conditional whose arms all fold). For a union of Data classes each member
     * re-homes independently; members with no override, and non-class members, stay at 200.
     *
     * @return list<array{0: string, 1: ?DType}>
     */
    private function placeReturn(string $status, ?DType $payload, DType $returnType, RouteContext $context): array
    {
        // Only a payload rendering itself re-homes: the bare object, or the framework's `toResponse()` of it,
        // which carries no status of its own ({@see FrameworkClasses::selfRendered()}). A status the code
        // stated is already the answer.
        if ($status !== self::DEFAULT_STATUS || $payload === null || FrameworkClasses::selfRendered($returnType) !== $payload) {
            return [[$status, $payload]];
        }

        if ($payload instanceof ClassT) {
            return $this->placeByStatuses($payload, $context->resolveResponseStatuses($payload->fqcn));
        }

        if ($payload instanceof UnionT) {
            $out = [];
            foreach ($payload->members as $member) {
                $out = $member instanceof ClassT
                    ? [...$out, ...$this->placeByStatuses($member, $context->resolveResponseStatuses($member->fqcn))]
                    : [...$out, [self::DEFAULT_STATUS, $member]];
            }

            return $out;
        }

        return [[$status, $payload]];
    }

    /**
     * The same body under each resolved status, or under 200 when no override folded.
     *
     * @param  list<int>  $statuses
     * @return list<array{0: string, 1: ?DType}>
     */
    private function placeByStatuses(DType $payload, array $statuses): array
    {
        if ($statuses === []) {
            return [[self::DEFAULT_STATUS, $payload]];
        }

        return array_map(static fn (int $s): array => [(string) $s, $payload], $statuses);
    }

    /**
     * The analysis whose return sites define the success body, plus the producer to attribute it to.
     * Usually the action's own analysis with a null producer (plain inference); a
     * {@see ResponseAnalysisTarget} redirect swaps in another method's analysis and its producer, and
     * records that method's dependency files so editing it invalidates the cached fragment.
     *
     * @return array{0: ActionAnalysis, 1: ?string}
     */
    private function responseAnalysis(RouteContext $context): array
    {
        $redirect = $context->responseAnalysisRedirect();
        if ($redirect === null) {
            return [$context->analysis(), null];
        }

        $analysis = $context->engine->analyzeAction($redirect->ref);
        $context->recordDependencyFiles($analysis->dependencyFiles);

        return [$analysis, $redirect->producer];
    }

    /**
     * Unwrap a return type to `(statuses, payloadType, isEmptyBody, headers, bodies, mediaType)`. A
     * `JsonResponse<payload, status, contentType>` yields the payload under each status it folds to (void
     * payload = empty body), sent as the media type the code stated where it stated one; an unparameterised
     * framework response goes to {@see frameworkResponse()}; anything else yields itself under 200. `bodies`
     * are media-type-keyed schemas the response class proves directly, rather than payload types the
     * converter has to map.
     *
     * @return array{0: non-empty-list<string>, 1: ?DType, 2: bool, 3: ?array<string, mixed>, 4: array<string, array<string, mixed>>, 5: ?string}
     */
    private function unwrap(DType $type, ?FileResponseVisitor $fileCalls): array
    {
        if ($type instanceof VoidT || $type instanceof NeverT) {
            return [[self::DEFAULT_STATUS], null, false, null, [], null];
        }

        // The engine writes a body and status it read onto the framework's class alone; a subclass it read
        // nothing off arrives bare, and is matched with its family below.
        if ($type instanceof ClassT && $type->fqcn === FrameworkClasses::JSON_RESPONSE && $type->typeArgs !== []) {
            $statuses = self::statusesOf($type->typeArgs);
            $payload = $type->typeArgs[0];

            if ($payload instanceof VoidT || $payload instanceof NeverT) {
                return [$statuses, null, true, null, [], null];
            }

            $stated = $type->typeArgs[2] ?? null;

            return [$statuses, FrameworkClasses::sentBy($type, $payload), false, null, [], $stated instanceof LiteralT && is_string($stated->value) ? $stated->value : null];
        }

        if ($type instanceof ClassT && FrameworkClasses::isResponse($type->fqcn)) {
            return [...$this->frameworkResponse($type, $fileCalls), null];
        }

        return [[self::DEFAULT_STATUS], $type, false, null, [], null];
    }

    /**
     * A framework response object handed back with no payload generic: transport, not a body, so only what
     * the class itself proves is documented. A redirect proves a 3xx plus `Location` and no body; a bare
     * JSON response proves a JSON body of an unrecovered shape, which converts to an open `{}` rather than
     * the no-body claim the class contradicts; a file or streamed response goes to {@see fileResponse()};
     * anything else proves neither media type nor shape. Each family is matched with its subclasses, so a
     * class whose own status and body went unread is documented as the framework class it extends.
     *
     * A redirect, file or stream the engine read a status for carries it as a `JsonResponse` does, in its
     * second type argument ({@see statusesOf()}). A redirect whose status was not read keeps the range.
     *
     * @return array{0: non-empty-list<string>, 1: ?DType, 2: bool, 3: ?array<string, mixed>, 4: array<string, array<string, mixed>>}
     */
    private function frameworkResponse(ClassT $type, ?FileResponseVisitor $fileCalls): array
    {
        if (FrameworkClasses::isRedirect($type->fqcn)) {
            $codes = StatusCodes::of($type->typeArgs[1] ?? null);

            return [$codes === null ? [self::REDIRECT_STATUS] : array_map(strval(...), $codes), null, true, self::LOCATION_HEADER, []];
        }

        if (FrameworkClasses::isJson($type->fqcn)) {
            return [[self::DEFAULT_STATUS], $type, false, null, []];
        }

        if (FrameworkClasses::isBinaryFile($type->fqcn) || FrameworkClasses::isStreamed($type->fqcn)) {
            return [self::statusesOf($type->typeArgs), ...$this->fileResponse($type, $fileCalls)];
        }

        return [[self::DEFAULT_STATUS], null, true, null, []];
    }

    /**
     * A file, download or streamed response. The class proves a body exists and that it is received as
     * opaque bytes; which media type and whether it is offered as a download live at the CALL, so the
     * recovered calls answer where there are any and the class's own fallback answers where there are
     * none ({@see BinaryRepresentation}). Several calls at one status become one content entry each.
     *
     * @return array{0: ?DType, 1: bool, 2: ?array<string, mixed>, 3: array<string, array<string, mixed>>}
     */
    private function fileResponse(ClassT $type, ?FileResponseVisitor $fileCalls): array
    {
        $calls = $fileCalls?->forClass($type->fqcn) ?? [];

        if ($calls === []) {
            return [null, false, null, $this->classBody($type->fqcn)];
        }

        $bodies = [];
        foreach ($calls as $call) {
            $bodies[$call->mediaType] = $call->schema;
        }

        return [null, false, $this->dispositionHeader($calls), $bodies];
    }

    /**
     * What the response CLASS alone proves, for a return whose building call was never reached. A streamed
     * JSON response fixes its own media type; nothing else does.
     *
     * @return array<string, array<string, mixed>>
     */
    private function classBody(string $fqcn): array
    {
        if (FrameworkClasses::isStreamedJson($fqcn)) {
            return ['application/json' => []];
        }

        return [BinaryRepresentation::ANY_MEDIA_TYPE => BinaryRepresentation::SCHEMA];
    }

    /**
     * The `Content-Disposition` the recovered calls prove, or null when they don't. Every call has to
     * agree: an action that both downloads and displays sets the header on one path and not the other, so
     * documenting either would be a claim about the wrong one. The example is only as specific as the
     * filename recovered — a header with no name behind it gets none.
     *
     * Not `required`, unlike {@see LOCATION_HEADER}: unanimity is computed over the calls that were
     * RECOVERED, and a call whose arguments would not fold is skipped rather than counted as a
     * disagreement. So "every path I could read sets it" is the honest claim, and "the server always
     * sends it" is one step further than the evidence goes.
     *
     * @param  list<FileResponseCall>  $calls
     * @return ?array<string, mixed>
     */
    private function dispositionHeader(array $calls): ?array
    {
        $disposition = $calls[0]->disposition;
        $filename = $calls[0]->filename;

        foreach ($calls as $call) {
            if ($call->disposition !== $disposition) {
                return null;
            }
            $filename = $call->filename === $filename ? $filename : null;
        }

        if ($disposition === null) {
            return null;
        }

        $header = [
            'description' => $disposition === FileResponseCall::ATTACHMENT
                ? 'Asks the client to save the body as a file rather than display it.'
                : 'Asks the client to display the body rather than save it.',
            'schema' => ['type' => 'string'],
        ];

        if ($filename !== null) {
            $header['example'] = sprintf('%s; filename="%s"', $disposition, $filename);
        }

        return ['Content-Disposition' => $header];
    }

    /**
     * The FQCN of a framework response whose body the document still cannot describe — the case that costs
     * a consumer something, so the one worth a diagnostic. A redirect isn't one: it proves all a redirect
     * has. Neither is a file, which the server labels with the type it finds; what remains is a body a callback
     * writes with no media type at all, or a JSON body of an unrecovered shape.
     *
     * @param  array<string, array<string, mixed>>  $bodies
     */
    private function unrecoveredResponse(DType $type, array $bodies, ?FileResponseVisitor $fileCalls): ?string
    {
        if (! $type instanceof ClassT || ! FrameworkClasses::isResponse($type->fqcn) || FrameworkClasses::isRedirect($type->fqcn)) {
            return null;
        }

        if (FrameworkClasses::isJson($type->fqcn)) {
            // Parameterised is not the same as recovered: a response the engine could only pin a STATUS on
            // — a fluent `->setStatusCode(202)` over a body it could not follow — carries an unresolved
            // payload arg, and its body is exactly as undescribed as a bare response's. A void payload is
            // the opposite case: `noContent()` proves there is no body to describe.
            $payload = $type->typeArgs[0] ?? null;

            // The engine writes a plain response it read on this class too, always with its media type.
            $class = ($type->typeArgs[2] ?? null) instanceof LiteralT ? 'response' : $type->fqcn;

            return $payload === null || $payload instanceof UnknownT ? $class : null;
        }

        if ($bodies === []) {
            return $type->fqcn;
        }

        foreach ($bodies as $mediaType => $schema) {
            if ($schema === [] || ($mediaType === BinaryRepresentation::ANY_MEDIA_TYPE && ! self::labelledFromFile($type->fqcn, $fileCalls))) {
                return $type->fqcn;
            }
        }

        return null;
    }

    /** Whether each response of the class whose media type nothing states is a file, which the server labels itself. */
    private static function labelledFromFile(string $fqcn, ?FileResponseVisitor $fileCalls): bool
    {
        $unstated = array_filter($fileCalls?->forClass($fqcn) ?? [], static fn (FileResponseCall $call): bool => $call->mediaType === BinaryRepresentation::ANY_MEDIA_TYPE);

        return FrameworkClasses::isBinaryFile($fqcn)
            || ($unstated !== [] && array_filter($unstated, static fn (FileResponseCall $call): bool => ! $call->fromFile) === []);
    }

    /**
     * Every status a `JsonResponse<payload, status>` can be sent with. No status argument at all is the
     * framework's 200, or a payload rendering itself, which {@see placeReturn()} re-homes; an int literal is
     * that code; a union of int literals is each of them (`$ok ? 200 : 503`), one response per code. Any
     * other status is one the code states and nothing could read, so it is `default` — never a code
     * the endpoint may not send.
     *
     * @param  list<DType>  $typeArgs
     * @return non-empty-list<string>
     */
    private static function statusesOf(array $typeArgs): array
    {
        $status = $typeArgs[1] ?? null;
        if ($status === null || $status instanceof PayloadStatusT) {
            return [self::DEFAULT_STATUS];
        }

        $codes = StatusCodes::of($status);

        return $codes === null ? [OperationDraft::UNREAD_STATUS] : array_map(strval(...), $codes);
    }

    /**
     * One response: the unioned payload schema under its resolved media type, or an empty body when
     * there's no payload (`noContent()`). Headers are the ones the return type itself proves — a
     * redirect's `Location`, a download's `Content-Disposition` — and are written as inference, not
     * fallback, since the code stated them. `$bodies` are schemas the response class proved directly,
     * sorted so which entry is primary follows from the set and not from return-path order.
     *
     * @param  list<array{DType, ?string}>  $payloads  each with the media type its code stated, if it stated one
     * @param  ?array<string, mixed>  $headers
     * @param  array<string, array<string, mixed>>  $bodies
     */
    private function emit(
        OperationDraft $operation,
        RouteContext $context,
        string $status,
        array $payloads,
        ?SourceLocation $location,
        ?string $producer,
        ?array $headers = null,
        array $bodies = [],
    ): void {
        // Anchor the body to the first contributing return path (design §4); no usable location means
        // a sourceless contribution rather than a churny one.
        $source = $location !== null ? $context->sourceAt($location) : null;

        $operation->answer($status, static function (ResponseDraft $response) use ($context, $status, $headers, $bodies, $source): void {
            $response->setDescription(self::KEY_DESCRIPTIONS[$status] ?? ReasonPhrase::of($status), Contribution::fallback());

            // The unread status is a stand-in, and the draft is told so: that is what lets a declaration retire
            // it and nothing else named `default` ({@see OperationDraft::supersedeUnreadStatus()}).
            if ($status === OperationDraft::UNREAD_STATUS) {
                $response->recordStatusPlacement(true);
            }

            if ($headers !== null) {
                $response->set('headers', $headers, Contribution::inference($context->actionSource()));
            }

            ksort($bodies);

            foreach ($bodies as $mediaType => $schema) {
                $content = $response->content($mediaType);
                foreach ($schema as $keyword => $value) {
                    $content->set((string) $keyword, $value, Contribution::inference($source));
                }
            }
        });

        // Apart from what is proved, which stands where one of these is of the same media type.
        if ($payloads !== [] && $operation->responseAt($status)?->isBodyless() !== true) {
            $operation->answer($status, fn (ResponseDraft $response) => $this->infer($response, $context, $payloads, $producer, $source));
        }
    }

    /**
     * @param  list<array{DType, ?string}>  $payloads  as {@see emit()} takes them
     */
    private function infer(ResponseDraft $response, RouteContext $context, array $payloads, ?string $producer, ?Source $source): void
    {
        foreach ($this->byMediaType($context, $payloads) as $mediaType => $group) {
            $type = count($group) === 1 ? $group[0] : UnionT::of($this->dedupe($group, $context));
            $result = $context->converter()->toSchema($type);

            $contribution = $producer !== null
                ? Contribution::forProducer($producer, $source, $result->confidence)
                : Contribution::inference($source, $result->confidence);

            // Registered even when the payload converted to an open `{}` — an absent content entry would
            // read as "no body at all", which is the one thing inference has ruled out.
            $content = $response->content($mediaType);
            foreach ($result->schema as $keyword => $value) {
                $content->set((string) $keyword, $value, $contribution);
            }
        }
    }

    /**
     * The status's payloads grouped by the media type each serialises as: the one its code stated in a
     * `Content-Type` header, or else the gated {@see PayloadMediaTypeResolver} chain's — JSON:API resources
     * answer `application/vnd.api+json`, a rendered view `text/html`, everything else the default
     * `application/json`. A return path that
     * negotiates between representations is one content entry per media type rather than one `anyOf`
     * under a media type half of it contradicts. Sorted, so which entry is primary follows from the set
     * of payloads and not from return-path order.
     *
     * @param  list<array{DType, ?string}>  $payloads
     * @return array<string, list<DType>>
     */
    private function byMediaType(RouteContext $context, array $payloads): array
    {
        $groups = [];
        foreach ($payloads as [$payload, $stated]) {
            $groups[$stated ?? $context->payloadMediaType($payload)][] = $payload;
        }

        ksort($groups);

        return $groups;
    }

    /**
     * One of each type, and one of an object both encoded and rendered where the two send the same body.
     *
     * @param  list<DType>  $types
     * @return list<DType>
     */
    private function dedupe(array $types, RouteContext $context): array
    {
        $byKey = [];
        foreach ($types as $type) {
            $byKey[$type->canonicalKey()] = $type;
        }

        $sent = static fn (DType $type): array => $context->converter()->toSchema($type)->schema;
        $twice = static fn (DType $type): bool => $type instanceof ClassT && FrameworkClasses::isEncoded($type) && array_filter(
            $byKey,
            static fn (DType $other): bool => $other instanceof ClassT && $other->fqcn === $type->fqcn && ! FrameworkClasses::isEncoded($other) && $sent($other) === $sent($type),
        ) !== [];

        return array_values(array_filter($byKey, static fn (DType $type): bool => ! $twice($type)));
    }
}
