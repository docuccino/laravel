<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Document\Operation;
use Docuccino\Core\Extensions\Context\BuildFindings;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Pipeline\OperationFragment;
use Docuccino\Laravel\Integrations\InferredHandler\HandlerDeferralReport;

/**
 * Deferral dedupe (design §6): the tier used to emit one `too-dynamic` diagnostic per (route × thrown
 * type) — 656 near-identical lines when run against a large production Laravel app. Now each route notes what it
 * met, and one summary per CALLBACK names the count and the first few exception types.
 */
$report = static fn (array ...$noted): array => (new HandlerDeferralReport)->report(new BuildFindings(new DocumentConfig('default', []), array_map(
    static fn (array $byCallback): OperationFragment => new OperationFragment('/a', 'get', Operation::fromArray([]), 'GET /a', notes: [HandlerDeferralReport::CHANNEL => $byCallback]),
    $noted,
)));
$messages = static fn (array $diagnostics): array => array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->message, $diagnostics);

it('says a type once, however many routes met it', function () use ($report): void {
    $diagnostics = $report(['App\\Renderer::__invoke' => ['A', 'B']], ['App\\Renderer::__invoke' => ['A']]);

    expect($diagnostics)->toHaveCount(1)->and($diagnostics[0]->message)->toContain('2 exception type(s): A, B;');
});

it('says the same whatever order the routes were met in', function () use ($report): void {
    // Two apps differing only in which route sorts first must publish the same line: the summary is a
    // function of what could not be folded, never of the order it was met.
    $routes = [['B\\Renderer::__invoke' => ['Zeta']], ['B\\Renderer::__invoke' => ['Alpha'], 'A\\Renderer::render' => ['Y']]];

    expect($report(...$routes))->toEqual($report(...array_reverse($routes)))
        ->and($report(...$routes)[1]->message)->toContain('Alpha, Zeta');
});

it('emits one summary diagnostic per callback with count + first few exception types', function () use ($report): void {
    $diagnostics = $report(['App\\Renderer::__invoke' => ['E1', 'E2', 'E3', 'E4', 'E5']]);

    expect($diagnostics)->toHaveCount(1)
        ->and($diagnostics[0]->code)->toBe('inferred-handler.too-dynamic')
        // A WARNING, and the reason is a prediction rather than a judgement about this document: where
        // this fires and the tier declines, the error is published with no `content`, and a contract test
        // on a response that really returns bytes fails against exactly that. `--fail-on=warning` starts
        // failing on it, which `diagnostics.accept` is the escape hatch for.
        ->and($diagnostics[0]->severity)->toBe(Severity::Warning)
        ->and($diagnostics[0]->message)->toContain('5 exception type(s)')
        ->and($diagnostics[0]->message)->toContain('E1, E2, E3')
        ->and($diagnostics[0]->message)->toContain('(and 2 more)')
        ->and($diagnostics[0]->message)->toContain('App\\Renderer::__invoke')
        // The help names both remedies — making the arm readable, and stating the response outright with
        // the attribute and the arguments that do it — and says that the attribute corrects the document
        // without silencing this, because the deferral is recorded before any attribute layer runs. It
        // calls itself a warning, since it is one, and it credits only the PAYLOAD with settling it: a
        // status or media type the arm folded is published and the deferral is recorded beside it —
        // InferredHandlerTest's "states the representation and the loss where it folded a status and no
        // body" is where that population is pinned.
        ->and($diagnostics[0]->help)->toBe(
            'Two remedies. Make the arm readable: return a JsonResponse — `response()->json(…)`, not a plain `response()`, a view or a redirect — with the payload written at that call site, and a literal integer status (`404`, not `$e->getCode()` or a ternary). The payload is what settles this: where only the status or the `Content-Type` folded, the response publishes that much and no shape, and this warning stands. Or state the response yourself with #[Response(status: 404, type: ErrorPayload::class)] on the action, which publishes the shape — it corrects the document without silencing this warning, and the warning keeps naming the callback.',
        );
});

it('emits one diagnostic per distinct callback, in sorted order', function () use ($report, $messages): void {
    $said = $messages($report(['B\\Renderer::__invoke' => ['X'], 'A\\Renderer::render' => ['Y']]));

    expect($said)->toHaveCount(2)
        ->and($said[0])->toContain('A\\Renderer::render')
        ->and($said[1])->toContain('B\\Renderer::__invoke');
});

it('produces no diagnostics when nothing deferred', function () use ($report): void {
    expect($report())->toBe([])->and($report([]))->toBe([]);
});
