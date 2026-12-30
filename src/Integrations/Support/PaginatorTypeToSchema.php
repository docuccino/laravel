<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Support;

use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\Contracts\TypeToSchema;
use Docuccino\Core\Extensions\Ordering\ExtensionOrder;
use Docuccino\Core\Extensions\Ordering\Priorities;
use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Extensions\Schema\SchemaResult;
use Docuccino\Core\Inference\DType\ArrayShapeField;
use Docuccino\Core\Inference\DType\ArrayShapeT;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Laravel\Integrations\ApiResources\WrappedResource;
use Docuccino\Laravel\Support\FrameworkClasses;
use Illuminate\Pagination\Paginator;

/**
 * A Laravel paginator as the page it is sent as ({@see PaginatorEnvelope}), wherever its type turns up. An
 * application's own paginator is that page only where the framework's methods send it; one that overrides
 * any of them sends what the override returns, so nothing is claimed of it. `EARLY` so core's class mapper
 * never reflects one into a component of its internals.
 */
#[ExtensionOrder(priority: Priorities::EARLY)]
final class PaginatorTypeToSchema implements TypeToSchema
{
    /**
     * The kinds an instance of each may be, narrowest type first. A type both the counted and the uncounted
     * page satisfy is either.
     */
    private const KINDS = [
        'Illuminate\\Contracts\\Pagination\\LengthAwarePaginator' => ['length'],
        'Illuminate\\Pagination\\Paginator' => ['simple'],
        'Illuminate\\Contracts\\Pagination\\Paginator' => ['simple', 'length'],
        'Illuminate\\Pagination\\AbstractPaginator' => ['simple', 'length'],
        'Illuminate\\Contracts\\Pagination\\CursorPaginator' => ['cursor'],
        'Illuminate\\Pagination\\AbstractCursorPaginator' => ['cursor'],
    ];

    /** What a paginator is sent by. A class overriding any of them sends what the override returns. */
    private const SENT_BY = ['toArray', 'jsonSerialize', 'toJson', 'linkCollection'];

    public function supports(DType $type): bool
    {
        return $type instanceof ClassT && self::kinds($type->fqcn) !== [];
    }

    public function toSchema(DType $type, SchemaContext $context): ?SchemaResult
    {
        if (! $type instanceof ClassT) {
            return null;
        }

        $own = ! in_array($type->fqcn, [...array_keys(self::KINDS), ...WrappedResource::PAGINATORS], true);
        if ($own) {
            $context->dependsOn(...DeclarationFiles::of($type->fqcn));
            if (! method_exists($type->fqcn, 'toArray') || ! FrameworkClasses::declaresAll($type->fqcn, self::SENT_BY)) {
                return new SchemaResult([], 0.4);
            }
        }

        // `<TKey, TValue>`, or the item alone as a docblock may write it of the framework's own. What another
        // number of arguments to an application's class means is that class's to say.
        $arguments = $type->typeArgs;
        $item = count($arguments) === 2 || (! $own && count($arguments) === 1) ? end($arguments) : null;
        $keyed = count($arguments) === 2 && $arguments[0] instanceof ScalarT && $arguments[0]->scalar === 'string';

        $kinds = self::kinds($type->fqcn);
        if (count($kinds) > 1) {
            return new SchemaResult($context->convert(UnionT::of(array_map(
                static fn (string $kind): ClassT => new ClassT(WrappedResource::PAGINATORS[$kind], $arguments),
                $kinds,
            ))));
        }

        $items = $item === null ? [] : $context->convert($item);
        $page = PaginationParts::hoist($context, PaginatorEnvelope::of($kinds[0], $items, $keyed, self::sendsCurrentPageUrl()), PaginatorEnvelope::parts($kinds[0]));

        // The component is one per item and kind, so a page whose body depends on more than those stays inline.
        $named = $item instanceof ClassT && ! $keyed && ! $context->describesRequest() ? $item->fqcn : null;

        return new SchemaResult(PageComponent::reference($context, $kinds[0], $named, $items, $page, bare: true) ?? $page);
    }

    /**
     * The kinds of paginator bodies of these types send: one alone, given to a JSON response, or a member
     * beside others.
     *
     * @param  array<array-key, DType>  $types
     * @return list<string>
     */
    public static function sentKinds(array $types): array
    {
        $kinds = [];
        foreach ($types as $type) {
            $kinds = [...$kinds, ...match (true) {
                $type instanceof UnionT => self::sentKinds($type->members),
                $type instanceof ArrayShapeT => self::sentKinds(array_map(static fn (ArrayShapeField $field): DType => $field->type, $type->fields)),
                $type instanceof ClassT => FrameworkClasses::isJson($type->fqcn) ? self::sentKinds(array_slice($type->typeArgs, 0, 1)) : self::kinds($type->fqcn),
                default => [],
            }];
        }

        return array_values(array_unique($kinds));
    }

    /** @return list<string> */
    private static function kinds(string $fqcn): array
    {
        foreach (self::KINDS as $paginator => $kinds) {
            if (is_a($fqcn, $paginator, true)) {
                return $kinds;
            }
        }

        return [];
    }

    /** Asked of the installed framework: Laravel 12 started sending it part way through the major. */
    private static function sendsCurrentPageUrl(): bool
    {
        return array_key_exists('current_page_url', (new Paginator([], 1, 1))->toArray());
    }
}
