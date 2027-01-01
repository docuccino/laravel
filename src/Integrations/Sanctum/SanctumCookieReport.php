<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\Sanctum;

use Docuccino\Core\Extensions\Context\BuildFindings;
use Docuccino\Core\Extensions\Contracts\BuildReporter;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Says once, per document, that the stateful scheme's cookie name came from the build environment. One cookie name
 * reaches every stateful operation, so raising it per route gives a 200-route app 200 identical warnings and makes
 * `--fail-on=warning` a thing teams switch off. Whether to report at all is {@see SanctumCookie::report()}'s decision.
 */
final class SanctumCookieReport implements BuildReporter
{
    public function __construct(private readonly ?ConfigRepository $config = null) {}

    public function report(BuildFindings $found): array
    {
        $pinned = $found->config->integration('sanctum')['cookie'] ?? null;
        $sessionCookie = $this->config?->get('session.cookie');
        $report = SanctumCookie::report($pinned, $sessionCookie, $this->config?->get('app.name'));

        return $report !== null && $found->publishesSecurityScheme(SanctumScheme::stateful(SanctumCookie::resolve($pinned, $sessionCookie))) ? [$report] : [];
    }
}
