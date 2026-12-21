<?php

namespace YesWiki\Import\Service;

use YesWiki\Content\Service\FormManager;
use YesWiki\Kernel\Entity\ConfigurationFile;
use YesWiki\Kernel\Service\ConfigurationFileProvider;
use YesWiki\Kernel\Service\ConfigurationService;

/** The data sources of the wiki's `dataSources` setting, read as they are now: a source saved by this very request is there. */
class DataSources
{
    public function __construct(
        private readonly ConfigurationService $configuration,
        private readonly FormManager $forms,
        private readonly SyncLog $log,
    ) {
    }

    /** @return array<string, array<string, mixed>> each source's options, by id */
    public function all(): array
    {
        return self::of($this->load());
    }

    /**
     * Saves a source and answers its id: a new one gets an id of its own, and so does the form it asks to create.
     *
     * @param array<string, mixed> $options
     */
    public function save(?string $id, array $options): string
    {
        $config = $this->load();
        $sources = self::of($config);
        $id ??= $this->newId($options, $sources);
        if (($options['formId'] ?? '') === 'new') {
            $reserved = array_map(intval(...), array_column($sources, 'formId'));
            $formId = $this->forms->findNewId();
            while (in_array($formId, $reserved, true)) {
                $formId++;
            }
            $options['formId'] = (string)$formId;
        }
        $config['dataSources'] = array_replace($sources, [$id => $options]);
        $config->write();

        return $id;
    }

    /** Deletes a source and its log, which the same source added again would otherwise show. */
    public function delete(string $id): void
    {
        $this->log->forget($id);
        $config = $this->load();
        $config['dataSources'] = array_diff_key(self::of($config), [$id => true]);
        $config->write();
    }

    /**
     * An id from what the source reads, followed by a number when another source reads the same.
     *
     * @param array<string, mixed>                $options
     * @param array<string, array<string, mixed>> $sources
     */
    private function newId(array $options, array $sources): string
    {
        $importer = (string)$options['importer'];
        $reads = [$importer, $options['url'] ?? $options['imap_server_and_folder'] ?? '', $options['remoteFormId'] ?? $options['listId'] ?? ''];
        $base = $id = strtolower($importer) . '_' . substr(sha1(implode('|', $reads)), 0, 12);
        for ($suffix = 2; isset($sources[$id]); $suffix++) {
            $id = $base . '_' . $suffix;
        }

        return $id;
    }

    private function load(): ConfigurationFile
    {
        $config = $this->configuration->getConfiguration(ConfigurationFileProvider::getConfigFileFromEnv());
        $config->load();

        return $config;
    }

    /** @return array<string, array<string, mixed>> */
    private static function of(ConfigurationFile $config): array
    {
        $sources = $config['dataSources'] ?? [];

        return is_array($sources) ? array_filter($sources, is_array(...)) : [];
    }
}
