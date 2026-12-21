<?php

namespace YesWiki\Import\Service;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Content\Entity\ContentTypeSchema;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\ListManager;
use YesWiki\Content\Service\PageManager;

abstract class Importer
{
    protected ParameterBagInterface $params;
    protected ContainerInterface $services;
    protected EntryManager $entryManager;
    protected ImporterManager $importerManager;
    protected FormManager $formManager;
    protected ListManager $listManager;
    /**
     * @var array<string, mixed> this importer's own data source options
     */
    protected array $config = [];

    public function __construct(
        protected string $source,
        ParameterBagInterface $params,
        ContainerInterface $services,
        EntryManager $entryManager,
        ImporterManager $importerManager,
        FormManager $formManager,
        ListManager $listManager
    ) {
        $this->params = $params;
        $this->services = $services;
        $this->entryManager = $entryManager;
        $this->importerManager = $importerManager;
        $this->formManager = $formManager;
        $this->listManager = $listManager;
        $dataSources = $params->has('dataSources') ? $params->get('dataSources') : [];
        $options = is_array($dataSources) ? ($dataSources[$source] ?? []) : [];
        $this->config = $this->checkConfig(is_array($options) ? $options : []);
    }

    /**
     * Check if config input is good enough to be used by Importer.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed> checked config
     */
    public function checkConfig(array $config)
    {
        return $config;
    }

    public function authenticate(): void
    {
    }

    /** Everything this source has to offer, in whatever shape it comes in. */
    public function getData(): mixed
    {
        return null;
    }

    /** The failure of a source that could not be read, thrown before anything is written here. */
    protected function unreadable(string $reason = ''): \RuntimeException
    {
        return new \RuntimeException(trim(_t('IMPORTER_SOURCE_UNREADABLE', ['url' => $this->config['url'] ?? '']) . ' ' . $reason));
    }

    /** Whether getData() brought something back, which a wipe waits for. */
    public function sourceAnswered(mixed $data): bool
    {
        return is_array($data) && $data !== [];
    }

    /**
     * The title of each item getData() brought back, for a look at the source before anything is written.
     *
     * @return list<string>
     */
    public function titles(mixed $data): array
    {
        return array_values(array_map(
            static fn (mixed $item): string => is_array($item) ? (string)($item['title'] ?? $item['bf_titre'] ?? '') : '',
            is_array($data) ? $data : []
        ));
    }

    /** Turn what getData() fetched into what syncData() writes. */
    public function mapData(mixed $data): mixed
    {
        return $data;
    }

    public function syncFormModel(): void
    {
    }

    /** Installs the form this importer fills, named after the source, unless the wiki has it. */
    protected function createFormIfMissing(string $label, string $template): void
    {
        if (!empty($this->formManager->getOne($this->config['formId']))) {
            echo 'Le formulaire existe déjà.' . "\n";

            return;
        }
        $label = (string)($this->config['name'] ?? $label);
        $this->formManager->create([
            'id' => $this->config['formId'],
            'label' => $label,
            'description' => $label,
            ContentTypeSchema::CONTENT_TYPE => ContentTypeSchema::TYPE_ENTRY,
            'template' => $template,
            'lang' => 'fr-FR',
            'only_one_entry' => 'N',
            'only_one_entry_message' => null,
        ]);
    }

    /**
     * @param array<mixed> $data
     */
    public function syncData(array $data): void
    {
    }

    /**
     * What an address offers this importer: the url to import from => a name for it, several when there is a choice, none when it is not for it.
     *
     * @return array<string, string>
     */
    public static function recognise(string $address, ContainerInterface $services): array
    {
        return [];
    }

    /**
     * The settings this importer needs, by name; those neither required nor flagged `visible` are folded under the advanced ones.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getAdminFields(): array
    {
        return [];
    }

    /** Whether this importer creates/updates Bazar entries and therefore needs a target Bazar formId. */
    public static function needsBazarForm(): bool
    {
        return true;
    }

    /**
     * The fields this importer writes into an entry, for the mapping table of an existing form.
     *
     * @return list<array{key: string, label: string}>
     */
    public static function getOwnFields(): array
    {
        return [];
    }

    /**
     * Whether this importer can offer a field-mapping table built from a remote form fetched live (ImporterManager::getFieldMapping()), rather than from a fixed getOwnFields() list.
     */
    public static function hasRemoteFieldMapping(): bool
    {
        return false;
    }

    /** Normalize a raw admin-posted field value before it's stored in config, e.g. */
    public static function normalizeAdminFieldValue(string $key, mixed $value): mixed
    {
        return $value;
    }

    /**
     * Normalize the whole set of admin-posted options before it's stored in config, for importers whose config keys can't be derived one field at a time (e.g.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function normalizeAdminOptions(array $options): array
    {
        return $options;
    }

    /**
     * Reverse of normalizeAdminOptions(): rebuild, from the stored config, the values to prefill the admin form with when editing a source, so that re-saving an unmodified source is a no-op.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function denormalizeAdminOptions(array $options): array
    {
        return $options;
    }

    /**
     * @template T
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function getService($class)
    {
        return $this->services->get($class);
    }

    /**
     * Creates or updates a list and says whether it was 'created', 'updated' or left 'unchanged'.
     *
     * @param array<mixed> $nodes
     */
    protected function writeList(string $id, string $title, array $nodes, ?string $origin = null): string
    {
        if (!$this->listManager->isList($id)) {
            $this->listManager->create($title, $nodes, $id, $origin);

            return 'created';
        }
        $pageManager = $this->getService(PageManager::class);
        $before = $pageManager->getOne($id, null, false, true)['body'] ?? null;
        $this->listManager->update($id, $title, $nodes, $origin);
        $after = $pageManager->getOne($id, null, false, true)['body'] ?? null;

        return $after === $before ? 'unchanged' : 'updated';
    }

    /**
     * Renames this importer's own field keys to the local form's, per config['fieldsMapping'].
     *
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    protected function applyFieldsMapping(array $entry): array
    {
        $mapping = $this->config['fieldsMapping'] ?? [];
        if (empty($mapping)) {
            return $entry;
        }
        $mapped = [];
        foreach ($entry as $key => $value) {
            $mapped[$mapping[$key] ?? $key] = $value;
        }

        return $mapped;
    }
}
