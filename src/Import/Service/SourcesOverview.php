<?php

namespace YesWiki\Import\Service;

use YesWiki\Admin\Service\DashboardData;
use YesWiki\Content\Service\FormManager;
use YesWiki\Import\Message\SyncDataSource;
use YesWiki\Kernel\Queue\QueueWording;
use YesWiki\Kernel\Service\Queue\QueueScheduleTicker;
use YesWiki\Kernel\Service\Queue\ScheduleHistory;

/** What the sources screen shows: each configured source with how its last sync went, and where the rest of the imported contents came from. */
class SourcesOverview
{
    public function __construct(
        private readonly DataSources $sources,
        private readonly DashboardData $data,
        private readonly FormManager $forms,
        private readonly SyncLog $log,
        private readonly ScheduleHistory $history,
        private readonly QueueScheduleTicker $ticker,
    ) {
    }

    /** @return array<string, array<string, mixed>> a card per configured source, by id */
    public function cards(): array
    {
        $entries = array_count_values(array_column($this->data->imported(), 'form'));
        $labels = $this->forms->getAllLabels();
        $history = $this->history->all();
        $schedule = array_column($this->ticker->tasks(), null, 'taskId');

        $cards = [];
        foreach ($this->sources->all() as $id => $options) {
            $taskId = (new SyncDataSource((string)$id))->taskId();
            $run = $this->log->getLastSync((string)$id);
            $dispatched = ($history[$taskId] ?? null)?->lastDispatchedAt;
            $finished = ($history[$taskId] ?? null)?->lastFinishedAt;
            $formId = (string)($options['formId'] ?? '');
            $output = $run['output'] ?? '';
            $cards[$id] = [
                'name' => (string)($options['name'] ?? $options['title'] ?? $options['url'] ?? $id),
                'importer' => (string)($options['importer'] ?? ''),
                'reads' => (string)($options['url'] ?? $options['imap_server_and_folder'] ?? ''),
                'formId' => $formId,
                'formLabel' => $labels[$formId] ?? null,
                'listId' => (string)($options['listId'] ?? ''),
                'entries' => $entries[$formId] ?? 0,
                'state' => match (true) {
                    $dispatched !== null && ($finished === null || $finished < $dispatched) => 'pending',
                    $run === null => 'never',
                    default => $run['failed'] ? 'failed' : 'done',
                },
                'last' => $run['time'] ?? null,
                'reason' => trim((string)strrchr("\n" . $output, "\n")),
                'output' => $output,
                'next' => $schedule[$taskId]['nextDueAt'] ?? null,
                'every' => isset($schedule[$taskId]) ? QueueWording::duration($schedule[$taskId]['everySeconds']) : null,
            ];
        }

        return $cards;
    }

    /** @return list<array<string, mixed>> the sites the imported contents came from, without what a configured source fills when $others */
    public function origins(bool $others): array
    {
        $imported = $this->data->imported();
        if ($others) {
            $sources = $this->sources->all();
            $forms = array_map(strval(...), array_column($sources, 'formId'));
            $lists = array_column($sources, 'listId');
            $imported = array_values(array_filter(
                $imported,
                static fn (array $entry): bool => !in_array($entry['form'], $forms, true) && !in_array($entry['tag'], $lists, true)
            ));
        }

        return DashboardData::byOrigin($imported);
    }
}
