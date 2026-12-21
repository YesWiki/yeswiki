<?php

namespace YesWiki\Admin\Service;

use YesWiki\Content\Service\PendingDecisions;
use YesWiki\Identity\Service\AclService;
use YesWiki\Import\Service\SourcesOverview;
use YesWiki\Kernel\Health\Finding;
use YesWiki\Kernel\Health\Severity;
use YesWiki\Kernel\Service\HealthService;

/** What waits for the current person on the dashboard: nothing is stored, so a line leaves once its cause does. */
class ToDo
{
    public function __construct(
        private readonly AclService $acls,
        private readonly PendingDecisions $decisions,
        private readonly HealthService $health,
        private readonly SourcesOverview $sources,
    ) {
    }

    /** @return list<array{icon: string, label: string, detail: string, route: string}> the updates only when asked, for they are read from a remote repository */
    public function items(bool $updates = false): array
    {
        $items = [];
        $decisions = $this->decisions->count();
        if ($decisions > 0) {
            $items[] = ['icon' => 'bulb', 'label' => _t('TODO_DECISIONS', ['count' => $decisions]), 'detail' => '', 'route' => 'dashboard/suggestions'];
        }
        if (!$this->acls->isAdmin()) {
            return $items;
        }

        foreach ($this->health->findings(Severity::Broken) as $finding) {
            $items[] = self::fromFinding($finding, 'heartbeat');
        }
        foreach ($this->sources->cards() as $source) {
            if ($source['state'] === 'failed') {
                $items[] = ['icon' => 'link', 'label' => _t('TODO_FAILED_SOURCE', ['name' => $source['name']]), 'detail' => $source['reason'], 'route' => 'dashboard/sources'];
            }
        }
        foreach ($updates ? $this->health->findings(null, 'admin/updates') : [] as $finding) {
            $items[] = self::fromFinding($finding, 'refresh');
        }

        return $items;
    }

    /** @return array{icon: string, label: string, detail: string, route: string} */
    private static function fromFinding(Finding $finding, string $icon): array
    {
        return ['icon' => $icon, 'label' => $finding->check->labelText(), 'detail' => $finding->detail, 'route' => $finding->check->route() ?? 'admin/health'];
    }
}
