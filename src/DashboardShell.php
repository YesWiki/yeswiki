<?php

namespace YesWiki\Core;

use YesWiki\Content\Service\ProposedEntries;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Health\Severity;
use YesWiki\Kernel\Service\HealthService;
use YesWiki\Kernel\Service\Queue\QueueHealthChecks;

/** What every screen rendered inside `@core/dashboard/layout.twig` has to tell the shell. */
trait DashboardShell
{
    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function dashboardShell(string $current, array $data = []): array
    {
        $connected = !empty($this->getService(AuthenticationService::class)->getLoggedUser());
        $isAdmin = $this->getService(AclService::class)->isAdmin();

        return $data + [
            'current' => $current,
            'is_admin' => $isAdmin,
            'is_connected' => $connected,
            'shell_scope' => $this->scopeOf($current),
            // The same count the chrome badge shows, on the rail entry that leads to it (ticket 52).
            'health_broken' => $isAdmin ? $this->getService(HealthService::class)->brokenCount() : 0,
            'suggestions_to_decide' => $connected ? count($this->getService(Suggestions::class)->toDecide()) + count($this->getService(ProposedEntries::class)->toDecide()) : 0,
            'queue_broken' => $isAdmin ? $this->brokenOn(QueueHealthChecks::ROUTE) : 0,
        ];
    }

    /** How many Broken findings send the admin to that screen. */
    private function brokenOn(string $route): int
    {
        return count($this->getService(HealthService::class)->findings(Severity::Broken, $route));
    }

    /** Which half of the rail this screen belongs to. */
    private function scopeOf(string $current): string
    {
        return $current === 'user' || str_starts_with($current, 'user/') ? 'account' : 'wiki';
    }
}
