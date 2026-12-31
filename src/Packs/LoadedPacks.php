<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Packs;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Packs\PackStatus;

/**
 * The packs of one build, as the extensions that carry them and what to report about them.
 *
 * @internal
 */
final readonly class LoadedPacks
{
    /**
     * @param  list<object>  $extensions  none where nothing applied, so a build without packs is unchanged
     * @param  list<PackStatus>  $statuses
     * @param  list<Diagnostic>  $diagnostics
     */
    public function __construct(
        public array $extensions = [],
        public array $statuses = [],
        public array $diagnostics = [],
    ) {}
}
