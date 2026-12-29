<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Docuccino\Core\Extensions\Context\DocumentContext;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\DocumentTransformer;
use Docuccino\Core\Extensions\Contracts\RouteNoteCollector;
use Docuccino\Core\Extensions\Document\UirDocumentDraft;
use Docuccino\Laravel\Routing\OasPath;

/**
 * Takes out of the document each operation a stand-in found the bundle may not publish. Failing its route would
 * not do: by default a route that fails is published all the same, as one that says nothing of who may call it.
 */
final class BundledOmissions implements DocumentTransformer, RouteNoteCollector
{
    private const string CHANNEL = 'tests.bundled-omissions';

    /** @var array<string, list<string>> methods, by path */
    private array $omitted = [];

    public static function record(RouteContext $context): void
    {
        $context->notes()->record(self::CHANNEL, OasPath::of($context->route->uri), $context->httpMethod());
    }

    public function channel(): string
    {
        return self::CHANNEL;
    }

    public function forget(): void
    {
        $this->omitted = [];
    }

    public function collect(string $key, array $values): void
    {
        $this->omitted[$key] = [...$this->omitted[$key] ?? [], ...$values];
    }

    public function transform(UirDocumentDraft $document, DocumentContext $context): void
    {
        $paths = $document->get('paths');
        foreach ($this->omitted as $path => $methods) {
            foreach ($methods as $method) {
                unset($paths[$path][strtolower($method)]);
            }
            if (($paths[$path] ?? null) === []) {
                unset($paths[$path]);
            }
        }
        $document->set('paths', $paths);
    }
}
