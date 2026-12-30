<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Support;

use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\PayloadStatusT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\TypeScope;
use PhpParser\Node;
use ReflectionMethod;

/**
 * FQCNs of framework classes referenced by string across the adapter (never `use`d — they may be
 * absent from the analysed app). One home for a string that would otherwise be re-declared per
 * consumer, reachable from both the built-in extensions and the integrations.
 */
final class FrameworkClasses
{
    /**
     * Illuminate's request. The receiver every trace-time read of request state hangs off — a page-size
     * query key, a route-name predicate — so the string and the match against it are here rather than
     * once per reader.
     */
    public const REQUEST = 'Illuminate\\Http\\Request';

    /** Illuminate's JSON response wrapper — the `JsonResponse<payload>` type integrations unwrap. */
    public const JSON_RESPONSE = 'Illuminate\\Http\\JsonResponse';

    /** The last type argument {@see sentBy()} marks an object with that a response only encodes. */
    private const ENCODED = 'Docuccino\\Laravel\\Support\\Encoded';

    /** Laravel's own JSON:API resource, whose `resolve()` puts the resource object under `data` itself. */
    private const JSON_API_RESOURCE = 'Illuminate\\Http\\Resources\\JsonApi\\JsonApiResource';

    /** Symfony's JSON response, which Illuminate's extends. */
    public const JSON_BASE = 'Symfony\\Component\\HttpFoundation\\JsonResponse';

    /** Illuminate's redirect. Always sets `Location`, and never carries a body of its own. */
    public const REDIRECT_RESPONSE = 'Illuminate\\Http\\RedirectResponse';

    /** Symfony's redirect, which Illuminate's extends. */
    public const REDIRECT_BASE = 'Symfony\\Component\\HttpFoundation\\RedirectResponse';

    /** Symfony's HttpFoundation response — the root every framework response class extends. */
    public const RESPONSE_BASE = 'Symfony\\Component\\HttpFoundation\\Response';

    /** Symfony's file response: `download()`/`file()` hand it back, and it serves a file from disk. */
    public const BINARY_FILE_RESPONSE = 'Symfony\\Component\\HttpFoundation\\BinaryFileResponse';

    /** Symfony's streamed response: a callback writes the body, so nothing about it is in the type. */
    public const STREAMED_RESPONSE = 'Symfony\\Component\\HttpFoundation\\StreamedResponse';

    /** Symfony's streamed JSON response, which `response()->streamJson()` hands back. */
    public const STREAMED_JSON_RESPONSE = 'Symfony\\Component\\HttpFoundation\\StreamedJsonResponse';

    /** The contract every Laravel collection implements — the base, Eloquent's and the lazy one. */
    public const ENUMERABLE = 'Illuminate\\Support\\Enumerable';

    /** The view contract `view()` is declared as returning; Laravel's own view implements it. */
    public const VIEW_CONTRACT = 'Illuminate\\Contracts\\View\\View';

    /**
     * The framework response classes an action is declared as returning. A response OBJECT is transport,
     * not an API contract — reflecting one documents PHP internals (`original`, `exception`, `headers`)
     * instead of the app. Deliberately not exhaustive: {@see isResponse()} also matches any loadable
     * subclass of the two hierarchy roots at the end, which are listed explicitly because
     * `is_subclass_of` does not match the class itself.
     *
     * @var list<string>
     */
    public const RESPONSE_CLASSES = [
        self::JSON_RESPONSE,
        self::REDIRECT_RESPONSE,
        'Illuminate\\Http\\Response',
        self::BINARY_FILE_RESPONSE,
        self::STREAMED_RESPONSE,
        self::STREAMED_JSON_RESPONSE,
        self::REDIRECT_BASE,
        self::RESPONSE_BASE,
    ];

    /**
     * The rendered-view classes an action is declared as returning. A view is transport too, but unlike a
     * response object it proves its own representation — HTML ({@see HtmlRepresentation}). Not exhaustive
     * either: {@see isView()} also matches any loadable implementation of the contract, which is listed
     * because `is_subclass_of` does not match the named type itself.
     *
     * @var list<string>
     */
    public const VIEW_CLASSES = [
        self::VIEW_CONTRACT,
        'Illuminate\\View\\View',
    ];

    /**
     * Whether an expression IS the request, as the scope types it. Subtype-aware, so an application's own
     * FormRequest answers the same as the base class a reader was written against.
     */
    public static function isRequest(Node\Expr $expr, TypeScope $scope): bool
    {
        $type = $scope->typeOf($expr);

        return $type instanceof ClassT && is_a($type->fqcn, self::REQUEST, true);
    }

    /** Whether an FQCN names a framework response object rather than a body the API hands back. */
    public static function isResponse(string $fqcn): bool
    {
        return in_array($fqcn, self::RESPONSE_CLASSES, true)
            || is_subclass_of($fqcn, self::RESPONSE_BASE, true);
    }

    /** Whether an FQCN names a rendered view: transport that serves HTML rather than a body to reflect. */
    public static function isView(string $fqcn): bool
    {
        return in_array($fqcn, self::VIEW_CLASSES, true)
            || is_subclass_of($fqcn, self::VIEW_CONTRACT, true);
    }

    /**
     * Whether `$method` as `$fqcn` has it is the framework's own, not an override. An anonymous class is named
     * for what it extends, so it is never the framework's.
     */
    public static function declares(string $fqcn, string $method): bool
    {
        $class = (new ReflectionMethod($fqcn, $method))->getDeclaringClass();

        return str_starts_with($class->getName(), 'Illuminate\\') && ! $class->isAnonymous();
    }

    /**
     * Whether the framework {@see declares()} each of `$methods` that `$fqcn` has.
     *
     * @param  list<string>  $methods
     */
    public static function declaresAll(string $fqcn, array $methods): bool
    {
        foreach ($methods as $method) {
            if (method_exists($fqcn, $method) && ! self::declares($fqcn, $method)) {
                return false;
            }
        }

        return true;
    }

    /** Whether an FQCN names a Laravel collection: a body sent as the array it holds. */
    public static function isCollection(string $fqcn): bool
    {
        return $fqcn === self::ENUMERABLE || is_subclass_of($fqcn, self::ENUMERABLE, true);
    }

    /**
     * Whether an FQCN names a JSON response: Illuminate's, Symfony's, or any subclass of them, a package's
     * included. Each sends a JSON body whatever its constructor does with it.
     */
    public static function isJson(string $fqcn): bool
    {
        return $fqcn === self::JSON_RESPONSE || $fqcn === self::JSON_BASE || is_subclass_of($fqcn, self::JSON_BASE, true);
    }

    /**
     * Whether an FQCN names a response whose body is a FILE the server reads. What it proves is a body of
     * bytes: the server labels it from the file's own type at send time, falling back to octet-stream.
     */
    public static function isBinaryFile(string $fqcn): bool
    {
        return $fqcn === self::BINARY_FILE_RESPONSE || is_subclass_of($fqcn, self::BINARY_FILE_RESPONSE, true);
    }

    /**
     * Whether an FQCN names a response a callback writes. The streamed JSON response is one too, but it
     * fixes its own media type, so it is separated out rather than degrading with the rest.
     */
    public static function isStreamed(string $fqcn): bool
    {
        return $fqcn === self::STREAMED_RESPONSE || is_subclass_of($fqcn, self::STREAMED_RESPONSE, true);
    }

    /** Whether an FQCN names the streamed JSON response: a JSON body, streamed, of an unstated shape. */
    public static function isStreamedJson(string $fqcn): bool
    {
        return $fqcn === self::STREAMED_JSON_RESPONSE || is_subclass_of($fqcn, self::STREAMED_JSON_RESPONSE, true);
    }

    /**
     * The object a return renders by its OWN rules: the returned value itself, or the payload of a
     * `JsonResponse<payload, PayloadStatusT, …>` — the framework rendering a resource or a Data object
     * through its `toResponse()`, which sends exactly what returning the object bare sends, status included,
     * whatever media type a header later stamps on it. Null for a response whose status the code stated,
     * and for any other response. The one reader of that marker in the adapter.
     */
    public static function selfRendered(DType $type): ?DType
    {
        if (! $type instanceof ClassT || ! self::isResponse($type->fqcn)) {
            return $type;
        }

        return $type->fqcn === self::JSON_RESPONSE && ($type->typeArgs[1] ?? null) instanceof PayloadStatusT
            ? $type->typeArgs[0]
            : null;
    }

    /**
     * `$payload` as the body `$response` sends. `response()->json($object)` only encodes it, and an object's
     * own envelope — a resource's `data`, a Data object's `data.wrap` — is added where it renders itself, which
     * a {@see PayloadStatusT} after the payload, or no status at all, says it does. An encoded one is marked ({@see isEncoded()}), or for a
     * JSON:API resource put under the `data` it encodes itself in.
     */
    public static function sentBy(ClassT $response, DType $payload): DType
    {
        if (count($response->typeArgs) < 2 || array_filter($response->typeArgs, static fn (DType $argument): bool => $argument instanceof PayloadStatusT) !== []) {
            return $payload;
        }
        if ($payload instanceof UnionT) {
            return UnionT::of(array_map(static fn (DType $member): DType => self::sentBy($response, $member), $payload->members));
        }
        if (! $payload instanceof ClassT) {
            return $payload;
        }

        return is_a($payload->fqcn, self::JSON_API_RESOURCE, true)
            ? new ArrayShapeT([new ArrayShapeField('data', $payload)])
            : new ClassT($payload->fqcn, [...$payload->typeArgs, new ClassT(self::ENCODED)]);
    }

    /** Whether `$payload` carries {@see sentBy()}'s mark: a response encodes it, and it does not render itself. */
    public static function isEncoded(DType $payload): bool
    {
        $last = $payload instanceof ClassT ? $payload->typeArgs[count($payload->typeArgs) - 1] ?? null : null;

        return $last instanceof ClassT && $last->fqcn === self::ENCODED;
    }

    /** Whether an FQCN names a redirect: a 3xx carrying a `Location` header and no body. */
    public static function isRedirect(string $fqcn): bool
    {
        return $fqcn === self::REDIRECT_BASE
            || $fqcn === self::REDIRECT_RESPONSE
            || is_subclass_of($fqcn, self::REDIRECT_BASE, true);
    }
}
