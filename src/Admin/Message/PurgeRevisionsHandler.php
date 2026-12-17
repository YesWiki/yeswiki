<?php

namespace YesWiki\Admin\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\ShareCredits;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\RuntimeConfig;

/**
 * Deletes the page versions older than the newest one itself older than `pages_purge_time`: one from before the window survives.
 * Does nothing when the wiki does not purge, or while it is hibernated now (an archive or an update under way).
 */
#[AsMessageHandler]
final class PurgeRevisionsHandler
{
    public function __construct(
        private readonly RuntimeConfig $config,
        private readonly DbService $dbService,
        private readonly HibernationService $hibernation,
        private readonly ShareCredits $credits,
    ) {
    }

    public function __invoke(PurgeRevisions $task): void
    {
        $days = (int)$this->config->getValue('pages_purge_time', 0);
        if ($days <= 0 || $this->hibernation->isWikiHibernatedNow()) {
            return;
        }

        $pages = trim($this->dbService->prefixTable('pages'));
        $triples = trim($this->dbService->prefixTable('triples'));
        $dateExpr = $this->dbService->dateSubDays($days);
        $ids = $this->dbService->loadAll(
            <<<SQL
            SELECT DISTINCT a.id FROM {$pages} a,{$pages} b
                WHERE a.latest = 'N'
                    AND b.latest = 'N'
                    AND a.time < {$dateExpr}
                    AND a.tag = b.tag
                    AND a.time < b.time
                    AND b.time < {$dateExpr}
                    AND a.tag NOT IN (SELECT t.resource FROM {$triples} t WHERE t.property = ?)
            SQL,
            [PageManager::TRASH_PROPERTY]
        );

        if ($ids === []) {
            return;
        }

        $deleted = array_map(static fn (array $row): int => (int)$row['id'], $ids);
        $this->dbService->query("DELETE FROM {$pages} WHERE id IN (" . implode(', ', $deleted) . ')');
        $this->credits->forget($deleted);
    }
}
