<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Extensions;

use Docuccino\Attributes\CookieParameter;
use Docuccino\Attributes\HeaderParameter;
use Docuccino\Attributes\PathParameter;
use Docuccino\Attributes\QueryParameter;
use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\OperationContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Extensions\Schema\ClosedList;
use Docuccino\Core\Extensions\Validation\DeepObjectMembers;
use Docuccino\Core\Facts\ParameterFact;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\TypeGrammar\DeclaredTypeParser;
use Docuccino\Laravel\Support\UnmatchedDeclaration;

/**
 * Applies the parameter attributes at the attribute precedence layer (design §7): query, header,
 * cookie and explicit path parameters. Type strings are parsed to a DType and converted through the
 * route's schema chain, so `#[QueryParameter(type: 'int')]` gives an integer schema. The subtractive
 * `#[IgnoreParam]` is {@see IgnoredParametersExtension}, which has to run after every producer.
 *
 * A `#[PathParameter]` naming no segment of the route template is withheld and reported rather than
 * minted — see {@see applyPathParameters()}, the one member here whose name cannot create what it names.
 * A `#[QueryParameter]` naming nothing at all is reported too: its name is optional only on a custom
 * filter class, where the filter's registration supplies it, and an action supplies none.
 *
 * A bracketed name (`#[QueryParameter('filter[status]')]`) patches the matching property of a deepObject
 * container parameter when one exists — type/description/format/example/default onto the property
 * schema, a stated `required` onto or off the container's `required` list — so the deepObject and flat
 * bracketed representations behave identically. Which container a bracketed name belongs to is
 * {@see DeepObjectMembers}'s reading, shared with the producer that recovers query parameters from
 * validation rules, so one name cannot land in two places depending on who wrote it.
 */
final class AttributeParametersExtension implements OperationExtension
{
    public function __construct(
        private readonly DeclaredTypeParser $types,
    ) {}

    public function phase(): OperationPhase
    {
        return OperationPhase::Parameters;
    }

    public function handle(OperationDraft $operation, OperationContext $context): void
    {
        $by = Contribution::attribute($context->actionSource());
        $unnamed = false;
        $required = $this->requiredMembers($operation, $context);
        foreach ($context->attributes()->all(QueryParameter::class) as $attribute) {
            if ($attribute->name === null) {
                $unnamed = true;

                continue;
            }

            // Each time it is said, since a declaration of the object itself may come between and replace its members.
            $isRequired = $attribute->required === null ? null : ($required[$attribute->name] ?? $attribute->required);

            $operation->state(new ParameterFact(
                'query',
                $attribute->name,
                $this->schema($operation, $context, 'query', $attribute->name, $attribute),
                $isRequired,
                $by,
                $attribute->description,
                default: $attribute->default,
                format: $attribute->format,
                example: $attribute->example,
            ));
        }

        // Once per route: two nameless declarations are one mistake, and the report names no parameter.
        if ($unnamed) {
            $context->components()->addDiagnostic(UnmatchedDeclaration::unnamedQueryParameter($context->actionSource(), $context->route()->signature()));
        }

        foreach ($context->attributes()->all(HeaderParameter::class) as $attribute) {
            $operation->state($this->fact($operation, $context, 'header', $attribute, $attribute->required, $by));
        }

        foreach ($context->attributes()->all(CookieParameter::class) as $attribute) {
            $operation->state($this->fact($operation, $context, 'cookie', $attribute, $attribute->required, $by));
        }

        $this->applyPathParameters($operation, $context, $by);
    }

    /**
     * Whether each member of an object is required, which the first declaration to say so decides: an action's before its class's.
     *
     * @return array<array-key, bool>
     */
    private function requiredMembers(OperationDraft $operation, OperationContext $context): array
    {
        $required = [];
        foreach ($context->attributes()->all(QueryParameter::class) as $attribute) {
            if ($attribute->name !== null && $attribute->required !== null && $operation->hasMember($attribute->name)) {
                $required[$attribute->name] ??= $attribute->required;
            }
        }

        return $required;
    }

    /**
     * The path attributes, which are the one kind that cannot MINT what it names: OAS requires every
     * `in: path` parameter to correspond to a template variable, so a name outside the route's own URI
     * would publish a document a validator rejects rather than no-op.
     *
     * So it is withheld rather than published, for every declaration and not only the reported ones.
     * That is the opposite call to an unresolvable security requirement, which is kept and reported
     * because dropping it would claim an endpoint is unauthenticated — a true fact with nowhere to
     * point. This parameter states nothing true: no request can carry it, because the URI has no place
     * to put it. Withholding therefore costs the consumer nothing and keeps the document valid.
     *
     * The report is for the ACTION's own declarations only. One on a controller covering a segment some
     * of its actions have is the ordinary way a class-level declaration is written, and an action
     * without that segment is not a mistake — the same scoping, for the same measurement, that
     * `#[IgnoreParam]`'s unmatched report uses. Withholding covers the inherited case regardless, so
     * silence there costs the document nothing.
     */
    private function applyPathParameters(OperationDraft $operation, OperationContext $context, Contribution $by): void
    {
        $direct = $context->attributes()->direct(PathParameter::class);
        $reported = [];

        foreach ($context->attributes()->all(PathParameter::class) as $attribute) {
            // A short form of the route leaves the segment off, and the full form documents it.
            if (in_array($attribute->name, $context->route()->omitted, true)) {
                continue;
            }

            if (! in_array($attribute->name, $context->pathParameters(), true)) {
                // Deduped: two declarations naming one missing segment are one mistake, and saying it
                // twice sends the reader looking for a second one.
                if (in_array($attribute, $direct, true) && ! in_array($attribute->name, $reported, true)) {
                    $reported[] = $attribute->name;

                    $context->components()->addDiagnostic(UnmatchedDeclaration::pathParameter(
                        $attribute->name,
                        $context->pathParameters(),
                        $context->actionSource(),
                        $context->route()->signature(),
                    ));
                }

                continue;
            }

            $operation->state($this->fact($operation, $context, 'path', $attribute, true, $by));
        }
    }

    /**
     * A null `required` is the absent argument: a declaration written to document a type must not de-require a
     * parameter an integration proved. A written `false` is the author's own statement and outranks that recovery.
     *
     * @param  'path'|'header'|'cookie'  $in
     */
    private function fact(OperationDraft $operation, OperationContext $context, string $in, HeaderParameter|CookieParameter|PathParameter $attribute, ?bool $required, Contribution $by): ParameterFact
    {
        return new ParameterFact(
            $in,
            $attribute->name,
            $this->schema($operation, $context, $in, $attribute->name, $attribute),
            $required,
            $by,
            $attribute->description,
            format: $attribute->format,
            example: $attribute->example,
        );
    }

    /**
     * What a declared type and closed list publish, short names resolved in the file they are written in. Null where
     * neither says anything. A list with no type is of what stands: the values of an item where that is a list.
     *
     * @param  'path'|'query'|'header'|'cookie'  $in
     * @return array<string, mixed>|null
     */
    private function schema(OperationDraft $operation, OperationContext $context, string $in, string $name, QueryParameter|HeaderParameter|CookieParameter|PathParameter $attribute): ?array
    {
        $schema = [];
        if ($attribute->type !== null) {
            $type = $this->types->forFile($context->attributes()->fileOf($attribute))->parseDeclared($attribute->type);
            $schema = $context->requestConverter()->toSchema($type)->schema;
        }
        if ($attribute->enum !== null) {
            $standing = $attribute->type === null ? $operation->shapeFound($in, $name) : $schema;
            $unusable = [];
            $closed = ClosedList::over($standing, $attribute->enum, $context->representation()->enumNaming, $unusable, $attribute->type, $in.' parameter `'.$name.'`', $context->actionSource(), $context->route()->signature());
            $schema = $unusable === [] ? $closed : $schema;
            array_map($context->components()->addDiagnostic(...), $unusable);
        }

        // `mixed` is no answer to what somebody else found.
        return $schema === [] ? null : $schema;
    }
}
