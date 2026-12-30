<?php

declare(strict_types=1);

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diff\DocumentDiffer;
use Docuccino\Core\Document\UirDocument;
use Docuccino\Core\Emit\OpenApi30DownlevelEmitter;
use Docuccino\Core\Emit\OpenApi31DownlevelEmitter;
use Docuccino\Core\Emit\OpenApi32Emitter;
use Docuccino\Core\Emit\Postman\CollectionEmitter;
use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Laravel\Tests\Fixtures\Webhooks\Collision\AlphaClaim;
use Docuccino\Laravel\Tests\Fixtures\Webhooks\Collision\BetaClaim;
use Docuccino\Laravel\Tests\Fixtures\Webhooks\Locality\Anchor\Anchor;
use Docuccino\Laravel\Tests\Fixtures\Webhooks\Locality\Neighbour\Neighbour;
use Docuccino\Laravel\Tests\Fixtures\Webhooks\Malformed\Reported;
use Docuccino\Laravel\Tests\Fixtures\Webhooks\Pinned\InternalOnly;
use Docuccino\Laravel\Tests\Support\BundledBuild;
use Docuccino\Laravel\Tests\Support\ThrowingTypeEngine;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;

/*
 * `#[Webhook]` end to end: discovery from a configured directory, the payload through the ordinary
 * type machinery, and the operation published under `webhooks` — where the emitters, the differ and
 * the canonicalizer have been waiting for a producer.
 */

/**
 * Point the document at a webhook directory the way the shipped config documents it — relative to the
 * application base path — by basing the app on the adapter package, so the fixtures sit inside it
 * exactly as `app/Webhooks` sits inside a real application.
 *
 * @return callable(array<string, mixed>): array<string, mixed>
 */
function withWebhooksIn(string $dir): callable
{
    app()->setBasePath(dirname(__DIR__, 2));

    return static function (array $raw) use ($dir): array {
        $raw['webhooks'] = ['dir' => $dir];

        return $raw;
    };
}

/** @return callable(array<string, mixed>): array<string, mixed> */
function withWorkbenchWebhooks(): callable
{
    return withWebhooksIn('workbench/app/Webhooks');
}

it('compiles the workbench webhook classes into the UIR byte-identical to its golden', function (): void {
    bindStubEngine();

    assertGolden('workbench-webhooks.uir.json', (new UirEmitter)->emit(generateDocument(withWorkbenchWebhooks())->document));
});

it('publishes one webhook per annotated class, and none for a class that opted out', function (): void {
    $document = stubDocumentArray(withWorkbenchWebhooks());

    // #[ExcludeFromDocs] filters a webhook class exactly as it filters a controller.
    expect(array_keys($document['webhooks']))->toBe(['form.submitted', 'widget.archived'])
        ->and($document['webhooks'])->not->toHaveKey('legacy.ping');
});

it('leaves the document alone when no webhook directory is configured', function (): void {
    expect(stubDocumentArray())->not->toHaveKey('webhooks');
});

it('reads the payload through the type machinery, as a $ref to the same component a route would get', function (): void {
    $document = stubDocumentArray(withWorkbenchWebhooks());
    $body = $document['webhooks']['widget.archived']['put']['requestBody'];

    // `payload:` named WidgetData, which the API-resource/Data machinery already documents — the
    // webhook body is a reference to that one component, not a second copy of its shape.
    expect($body['required'])->toBeTrue()
        ->and($body['content']['application/json']['schema'])->toBe(['$ref' => '#/components/schemas/WidgetData'])
        ->and($document['components']['schemas']['WidgetData']['properties'])->toHaveKeys(['id', 'name', 'status']);
});

it('carries the class docblock, its #[Group] and its #[DeprecatedOperation] onto the operation', function (): void {
    $document = stubDocumentArray(withWorkbenchWebhooks());
    $submitted = $document['webhooks']['form.submitted']['post'];
    $archived = $document['webhooks']['widget.archived']['put'];

    expect($submitted['summary'])->toBe('A form was submitted.')
        ->and($submitted['description'])->toContain('exponential backoff')
        ->and($submitted['tags'])->toBe(['Forms'])
        ->and($submitted['operationId'])->toBe('form.submitted')
        ->and($archived['deprecated'])->toBeTrue();
});

/**
 * A webhook is built by its own reader rather than by the overrides extension, so the two spellings of
 * "deprecated" have to be honoured here as well — a receiver reading the published contract learns
 * nothing from a tag a route operation would have published.
 */
it('marks a webhook deprecated from either spelling, and publishes the reason with it', function (): void {
    $webhooks = stubDocumentArray(withWebhooksIn('tests/Fixtures/Webhooks/Deprecated'))['webhooks'];

    $tag = $webhooks['tag.retired']['post'];
    $label = $webhooks['label.retired']['post'];

    expect($tag['deprecated'])->toBeTrue()
        ->and($tag['description'])->toBe('**Deprecated:** Replaced by label.retired.')
        ->and($label['deprecated'])->toBeTrue()
        ->and($label['description'])->toBe('**Deprecated:** Replaced by taxonomy.changed.');
});

it('documents what the receiver is expected to answer', function (): void {
    $document = stubDocumentArray(withWorkbenchWebhooks());

    // The default acknowledgement is what a receiver must return for the delivery to count…
    expect($document['webhooks']['form.submitted']['post']['responses']['200']['description'])->toBe('Delivery accepted.')
        // …and #[Response] on the class documents any other status the sender acts on.
        ->and($document['webhooks']['widget.archived']['put']['responses']['202']['description'])->toBe('Queued for processing.');
});

it('takes every #[Webhook] parameter from the attribute', function (string $name, string $method, callable $assert): void {
    $document = stubDocumentArray(withWebhooksIn('tests/Fixtures/Webhooks/Params'));

    expect($document['webhooks'])->toHaveKey($name)
        ->and(array_keys($document['webhooks'][$name]))->toBe([$method]);

    $assert($document['webhooks'][$name][$method]);
})->with([
    'name, and post as the method a receiver implements' => ['params.defaults', 'post', function (array $operation): void {
        expect($operation['requestBody']['content'])->toHaveKey('application/json');
    }],
    'method, normalised to the path-item member' => ['params.method', 'patch', function (array $operation): void {
        expect($operation['operationId'])->toBe('params.method');
    }],
    'payload, as a type string rather than only a class' => ['params.payload', 'post', function (array $operation): void {
        expect($operation['requestBody']['content']['application/json']['schema']['properties'])->toHaveKeys(['id', 'name']);
    }],
    'mediaType, for a delivery that is not plain JSON' => ['params.media-type', 'post', function (array $operation): void {
        expect(array_keys($operation['requestBody']['content']))->toBe(['application/cloudevents+json']);
    }],
]);

it('degrades what it cannot take at its word, publishes what it can, and says so', function (): void {
    bindStubEngine();

    $result = generateDocument(withWebhooksIn('tests/Fixtures/Webhooks/Degraded'));
    $document = $result->document->toArray();
    $codes = array_map(static fn (Diagnostic $d): string => $d->code, $result->diagnostics);
    $unresolved = array_values(array_filter(
        $result->diagnostics,
        static fn (Diagnostic $d): bool => $d->code === 'webhook.payload-unresolved',
    ));

    expect($codes)->toContain('webhook.name-invalid', 'webhook.method-unknown', 'webhook.payload-unresolved')
        // A nameless webhook has no key to be published under, so it is omitted rather than guessed at.
        ->and(array_keys($document['webhooks']))->toBe(['degraded.odd-method', 'degraded.unresolvable', 'degraded.untouched'])
        // An unrepresentable method degrades to the one every webhook uses rather than emitting a
        // path-item member OpenAPI has no slot for.
        ->and(array_keys($document['webhooks']['degraded.odd-method']))->toBe(['post'])
        // A payload that resolves to no shape is published as an unconstrained body — vague and true.
        ->and($document['webhooks']['degraded.unresolvable']['post']['requestBody']['content']['application/json']['schema'])->toBe([])
        // And the notice says what the RECOVERY came back with: an overlay answers the same body, so a
        // claim about the finished webhook would be one no edit could clear
        // (docs/design/defect-classes.md §"A diagnostic that asserts an outcome it never reads").
        ->and($unresolved[0]->message)->toContain('the body recovered for it is an unconstrained object')
        ->and($unresolved[0]->message)->not->toContain('documented')
        // …and the webhook beside them is untouched by any of it.
        ->and($document['webhooks']['degraded.untouched']['post']['operationId'])->toBe('degraded.untouched');
});

it('reports an unreadable attribute on a webhook class, and publishes the webhook anyway', function (): void {
    bindStubEngine();

    $result = generateDocument(withWebhooksIn('tests/Fixtures/Webhooks/Malformed'));
    $reports = diagnosticsCoded($result->diagnostics, 'attribute.unreadable');

    expect($reports)->toHaveCount(1)
        ->and($reports[0]->severity->value)->toBe('warning')
        ->and($reports[0]->message)->toBe(sprintf(
            'The #[Group] on %s could not be instantiated and was ignored.',
            Reported::class,
        ))
        ->and($reports[0]->help)->toContain('TypeError')
        // A webhook has no route, so there is no signature to hang the report on.
        ->and($reports[0]->routeSignature)->toBeNull()
        ->and(array_keys($result->document->toArray()['webhooks']))->toBe(['malformed.reported']);
});

it('settles two classes claiming one webhook name on the pair, not on which was met first', function (): void {
    bindStubEngine();

    $result = generateDocument(withWebhooksIn('tests/Fixtures/Webhooks/Collision'));
    $collisions = diagnosticsCoded($result->diagnostics, 'webhook.name-collision');

    expect($collisions)->toHaveCount(1)
        ->and($collisions[0]->severity->value)->toBe('error')
        ->and($collisions[0]->message)->toContain(AlphaClaim::class)
        ->and($collisions[0]->message)->toContain(BetaClaim::class)
        // The lower FQCN keeps the name, so the answer is a function of the two contestants.
        ->and($result->document->toArray()['webhooks']['collision.claimed']['post']['operationId'])->toBe('collision.claimed');
});

it('pins a webhook to the documents #[InDocs] names', function (): void {
    bindStubEngine();

    // The document the pin names has to EXIST for this to be a test of pinning: with `internal`
    // unconfigured the webhook would be absent because the key names nothing, which is a different fact
    // and now has a diagnostic of its own.
    setBuild('documents.internal', ['info' => ['title' => 'Internal', 'version' => '1.0.0']]);

    $result = generateDocument(withWebhooksIn('tests/Fixtures/Webhooks/Pinned'));

    expect(array_keys($result->document->toArray()['webhooks']))->toBe(['pinned.everywhere'])
        ->and(diagnosticsCoded($result->diagnostics, 'attribute.in-docs-unknown'))->toBe([]);
});

it('reports a webhook pinned to a document nobody configured, naming the class', function (): void {
    bindStubEngine();

    // No `internal` document this time: the webhook is in none of them, and the only evidence is a
    // `webhooks` map that is one entry short — which reads exactly like a webhook somebody meant to
    // keep out.
    $result = generateDocument(withWebhooksIn('tests/Fixtures/Webhooks/Pinned'));
    $reported = diagnosticsCoded($result->diagnostics, 'attribute.in-docs-unknown');

    expect(array_keys($result->document->toArray()['webhooks']))->toBe(['pinned.everywhere'])
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->message)->toContain('"internal"')
        // A webhook has no route signature, so the class is what sends the reader to the declaration.
        ->and($reported[0]->message)->toContain(InternalOnly::class);
});

it('identifies a webhook operation the way the differ expects to find it', function (): void {
    $document = stubDocumentArray(withWorkbenchWebhooks());
    $id = $document['webhooks']['form.submitted']['post']['x-docuccino']['id'];

    expect($id)->toStartWith('op:v1:')
        // Stable across builds, and a function of the name rather than of discovery order.
        ->and(stubDocumentArray(withWorkbenchWebhooks())['webhooks']['form.submitted']['post']['x-docuccino']['id'])->toBe($id);
});

it('publishes the page a paginator sends as the payload of a webhook', function (): void {
    bootLaravelData('data');
    bindStubEngine();
    $document = generateDocument(withWebhooksIn('tests/Fixtures/Webhooks/Paged'))->document->toArray();
    $body = $document['webhooks']['authors.listed']['post']['requestBody']['content']['application/json']['schema'];

    expect(resolveSchema($document, $body)['properties'])->toHaveKeys(['data', 'current_page', 'total', 'links']);
});

it('survives every OpenAPI version the exporter offers, and says what 3.0 loses', function (): void {
    bindStubEngine();

    $document = generateDocument(withWorkbenchWebhooks())->document;

    $oas32 = (new OpenApi32Emitter)->emitWithReport($document);
    $oas31 = (new OpenApi31DownlevelEmitter)->emitWithReport($document);
    $oas30 = (new OpenApi30DownlevelEmitter)->emitWithReport($document);

    /** @var array<string, mixed> $decoded32 */
    $decoded32 = json_decode($oas32->output, true, flags: JSON_THROW_ON_ERROR);
    /** @var array<string, mixed> $decoded31 */
    $decoded31 = json_decode($oas31->output, true, flags: JSON_THROW_ON_ERROR);

    expect(array_keys($decoded32['webhooks']))->toBe(['form.submitted', 'widget.archived'])
        ->and(array_keys($decoded31['webhooks']))->toBe(['form.submitted', 'widget.archived'])
        // 3.0 has no `webhooks` member at all, so the contract is dropped — and named, not counted.
        ->and($oas30->output)->not->toContain('form.submitted')
        ->and(array_map(static fn (Diagnostic $d): string => $d->code, $oas30->report->warnings()))->toContain('downlevel.webhooks')
        ->and(implode(' ', array_map(static fn (Diagnostic $d): string => $d->message, $oas30->report->warnings())))
        ->toContain('form.submitted, widget.archived');
});

it('reports the webhooks a Postman collection has nowhere to put', function (): void {
    bindStubEngine();

    $report = (new CollectionEmitter)->emitWithReport(generateDocument(withWorkbenchWebhooks())->document)->report;

    expect(array_map(static fn (Diagnostic $d): string => $d->code, $report->warnings()))->toContain('postman.webhooks-dropped');
});

it('transcodes losslessly into OAS 3.2', function (): void {
    bindStubEngine();

    $document = generateDocument(withWorkbenchWebhooks())->document;

    /** @var array<string, mixed> $uir */
    $uir = json_decode((new UirEmitter)->emit($document), true, flags: JSON_THROW_ON_ERROR);
    /** @var array<string, mixed> $openapi */
    $openapi = json_decode((new OpenApi32Emitter)->emit($document), true, flags: JSON_THROW_ON_ERROR);

    expect($openapi['webhooks'])->toBe(stripDocuccino($uir)['webhooks']);
});

it('validates against the UIR schema with webhooks in it', function (): void {
    bindStubEngine();

    $result = generateDocument(withWorkbenchWebhooks());

    expect(diagnosticsCoded($result->diagnostics, 'document.schema-invalid'))->toBe([]);
});

it('diffs a produced webhook as the operation it is', function (): void {
    $build = static function (string $dir, ?callable $engine = null): array {
        app()->instance(TypeEngine::class, ($engine ?? static fn (): TypeEngine => WorkbenchEngine::make(classOverrides: [
            Anchor::class => new ClassMetadata(Anchor::class, [new PropertyMetadata('id', ScalarT::int())]),
            Neighbour::class => new ClassMetadata(Neighbour::class, [new PropertyMetadata('reference', ScalarT::string())]),
        ]))());

        return generateDocument(withWebhooksIn($dir))->document->toArray();
    };

    $alone = $build('tests/Fixtures/Webhooks/Locality/Anchor');
    $beside = $build('tests/Fixtures/Webhooks/Locality');
    $widened = $build('tests/Fixtures/Webhooks/Locality/Anchor', static fn (): TypeEngine => WorkbenchEngine::make(classOverrides: [
        Anchor::class => new ClassMetadata(Anchor::class, [
            new PropertyMetadata('id', ScalarT::int()),
            new PropertyMetadata('occurredAt', ScalarT::string()),
        ]),
    ]));

    $resummarised = $alone;
    $resummarised['webhooks']['locality.anchor']['post']['summary'] = 'The anchor, described again.';

    $differ = new DocumentDiffer;
    $added = $differ->diff(UirDocument::fromArray($alone), UirDocument::fromArray($beside));
    $removed = $differ->diff(UirDocument::fromArray($beside), UirDocument::fromArray($alone));
    $widenedChanges = $differ->diff(UirDocument::fromArray($alone), UirDocument::fromArray($widened));
    $edited = $differ->diff(UirDocument::fromArray($alone), UirDocument::fromArray($resummarised));

    $codes = static fn ($changeset): array => array_map(static fn ($change): string => $change->code.' '.$change->path, $changeset->changes);

    expect($codes($added))->toContain('operation.added POST webhooks.locality.neighbour')
        ->and($codes($removed))->toContain('operation.removed POST webhooks.locality.neighbour')
        // Editing a webhook is one operation changed, not a pair swapped — which is what the identity
        // minted for it buys, and what the differ has always expected to find there.
        ->and($codes($edited))->toBe(['operation.summary-changed POST webhooks.locality.anchor'])
        // Its payload is a $ref like any other body, so widening it is reported where the shape lives.
        ->and($codes($widenedChanges))->toContain('schema.property-added components.schemas.Anchor.properties.occurredAt')
        ->and(array_filter($codes($widenedChanges), static fn (string $entry): bool => str_starts_with($entry, 'operation.')))->toBe([]);
});

it('keeps a webhook whose payload blows up out of the document, and says which one', function (): void {
    app()->instance(TypeEngine::class, new ThrowingTypeEngine(
        WorkbenchEngine::make(),
        throwingClass: Anchor::class,
        message: 'the analyzer gave up',
    ));

    $result = generateDocument(withWebhooksIn('tests/Fixtures/Webhooks/Locality'));
    $failures = diagnosticsCoded($result->diagnostics, 'webhook.build-failed');

    expect($failures)->toHaveCount(1)
        ->and($failures[0]->severity->value)->toBe('error')
        ->and($failures[0]->message)->toContain('locality.anchor', 'the analyzer gave up')
        // The webhook beside it is documented as if nothing happened.
        ->and(array_keys($result->document->toArray()['webhooks']))->toBe(['locality.neighbour']);
});

it('reports a webhook directory it cannot read, and documents everything else', function (string $dir, string $code): void {
    bindStubEngine();

    $result = generateDocument(withWebhooksIn($dir));

    expect(diagnosticsCoded($result->diagnostics, $code))->toHaveCount(1)
        ->and($result->document->toArray())->not->toHaveKey('webhooks')
        ->and($result->document->toArray()['paths'])->not->toBeEmpty();
})->with([
    'a directory that is not there' => ['app/NoSuchWebhooks', 'webhook.dir-missing'],
    'a relative path that climbs out of the application' => ['../../../etc', 'webhook.dir-escapes-base'],
]);

it('trusts an absolute webhook directory the way it trusts an absolute content directory', function (): void {
    bindStubEngine();

    // Outside the application, so it survives config relativisation as written. Developer-authored
    // config is trusted; only a RELATIVE path is confined, which is what the escape check is for.
    $dir = sys_get_temp_dir().'/docuccino-webhooks-'.uniqid('', true);
    mkdir($dir, 0777, true);

    try {
        $result = generateDocument(withWebhooksIn($dir));

        expect(diagnosticsCoded($result->diagnostics, 'webhook.dir-escapes-base'))->toBe([])
            ->and(diagnosticsCoded($result->diagnostics, 'webhook.dir-missing'))->toBe([])
            ->and($result->document->toArray())->not->toHaveKey('webhooks');
    } finally {
        rmdir($dir);
    }
});

it('publishes the same from a bundle', function (): void {
    bindStubEngine();
    setDocuments(['default' => withWorkbenchWebhooks()(documentSettings())]);
    BundledBuild::expectGolden('workbench-webhooks.uir.json', generateDocument(...));
});

it('publishes every way to declare a webhook the same from a bundle', function (string $dir, int $webhooks): void {
    bindStubEngine();
    $build = static fn (): GenerationResult => generateDocument(withWebhooksIn($dir));
    [$json, $direct] = BundledBuild::collect(build: $build);
    $bundle = json_decode($json);

    expect($bundle->webhooks)->toHaveCount($webhooks)
        ->and(BundledBuild::from($json, build: $build))->toBe($direct);

    // The one taken out of the bundle is in the application still, so it was the bundle that was read.
    $gone = array_shift($bundle->webhooks)->name;
    $published = json_decode(BundledBuild::from((string) json_encode($bundle, JSON_PRESERVE_ZERO_FRACTION), build: $build)[0], true)['webhooks'] ?? [];
    expect(array_keys(json_decode($direct[0], true)['webhooks']))->toContain($gone)
        ->and(array_keys($published))->toHaveCount($webhooks - 1)->not->toContain($gone);
})->with([
    'internal, grouped, deprecated, with answers of its own' => ['workbench/app/Webhooks', 2],
    'deprecated in either way' => ['tests/Fixtures/Webhooks/Deprecated', 2],
    'with another method, media type or payload' => ['tests/Fixtures/Webhooks/Params', 4],
    'with a payload nothing could read' => ['tests/Fixtures/Webhooks/Degraded', 3],
]);
