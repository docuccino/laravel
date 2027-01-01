<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Sanctum;

use Docuccino\Attributes\Abilities;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Laravel\Packs\BuiltInPack;

/**
 * What Sanctum's middleware asks of a token, as `resources/packs/sanctum-abilities.yaml` says it, and then
 * what each `#[Abilities]` attribute does, which asks for all of its own.
 */
final class SanctumAbilitiesExtension extends BuiltInPack
{
    protected const string PACK = 'sanctum-abilities';

    protected function requirements(RouteContext $context): array
    {
        $requirements = parent::requirements($context);
        foreach ($context->attributes->all(Abilities::class) as $attribute) {
            if ($attribute->abilities !== []) {
                $requirements[] = ['grant' => 'tokenAbility', 'match' => 'all', 'values' => array_values(array_unique($attribute->abilities)), 'realm' => null];
            }
        }

        return $requirements;
    }
}
