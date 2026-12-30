<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\FormRequest;

use Docuccino\Core\Extensions\Context\OperationContext;
use Docuccino\Core\Extensions\Validation\ValidationRule;
use WeakMap;

/**
 * The input keys each operation's body gave up because the server reads them from another part of the
 * request, each with the rules it took along and whether those refuse the null an unsent part leaves.
 *
 * @phpstan-type MovedInput array{in: 'header'|'query'|'path', name: string, rules: list<ValidationRule>, rejectsNull: bool}
 */
final class MovedInputs
{
    public const HEADER = 'header';

    public const QUERY = 'query';

    public const PATH = 'path';

    /** @var WeakMap<OperationContext, array<string, MovedInput>>|null */
    private static ?WeakMap $moved = null;

    /**
     * Added to, never replaced: a second rule set published for the route keeps the first one's moves.
     *
     * @param  array<string, MovedInput>  $moved
     */
    public static function add(OperationContext $context, array $moved): void
    {
        self::$moved ??= new WeakMap;
        self::$moved[$context] = array_replace(self::$moved[$context] ?? [], $moved);
    }

    /**
     * @return array<string, MovedInput>
     */
    public static function of(OperationContext $context): array
    {
        return self::$moved[$context] ?? [];
    }
}
