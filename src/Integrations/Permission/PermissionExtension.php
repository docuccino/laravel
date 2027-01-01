<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Permission;

use Docuccino\Laravel\Packs\BuiltInPack;

/** What `spatie/laravel-permission`'s middleware asks of a caller, as `resources/packs/permission.yaml` says it. */
final class PermissionExtension extends BuiltInPack
{
    protected const string PACK = 'permission';
}
