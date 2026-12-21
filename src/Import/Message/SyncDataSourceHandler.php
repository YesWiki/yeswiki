<?php

namespace YesWiki\Import\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use YesWiki\Import\Service\DataSources;
use YesWiki\Import\Service\ImporterManager;
use YesWiki\Import\Service\SyncLog;

/**
 * Imports one data source, and records what happened for the sources screen whether it worked or not;
 * a failure is logged and thrown again for the queue to retry. A source removed from the configuration meanwhile is skipped.
 */
#[AsMessageHandler]
final class SyncDataSourceHandler
{
    public function __construct(
        private readonly DataSources $sources,
        private readonly ImporterManager $importers,
        private readonly SyncLog $log,
    ) {
    }

    public function __invoke(SyncDataSource $task): void
    {
        $options = $this->sources->all()[$task->sourceId] ?? null;
        if ($options === null) {
            return;
        }

        ob_start();
        try {
            $result = $this->importers->syncSource($task->sourceId, $options);
        } catch (\Throwable $failed) {
            $this->log->recordRun($task->sourceId, trim(ob_get_clean() . "\n" . $failed->getMessage()), true);

            throw $failed;
        }
        $this->log->recordRun($task->sourceId, trim(ob_get_clean() . "\n" . $result));
    }
}
