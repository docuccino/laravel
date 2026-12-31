<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\ClosedLists;

use Docuccino\Attributes\Enum;

/** Closed lists that no type shows. */
final class ShipmentData
{
    #[Enum(['draft', 'in-transit'])]
    public string $state = 'draft';

    #[Enum([1, 2])]
    public ?int $priority = null;

    /** @var list<string> */
    #[Enum(['fragile', 'cold'])]
    public array $labels = [];

    /** @var array<string, string> */
    #[Enum(['yes', 'no'])]
    public array $answers = [];

    #[Enum(['a'])]
    public array $anything = [];

    #[Enum(['a'])]
    public ?array $nothing = null;
}
