<?php

namespace YesWiki\Bazar\Field;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Bazar\Service\EntryOptionsService;
use YesWiki\Bazar\Service\ExternalBazarService;
use YesWiki\Bazar\Service\ListManager;
use YesWiki\Bazar\Service\SearchManager;
use YesWiki\Wiki;

abstract class EnumField extends BazarField
{
    protected $options;
    protected $optionsUrls; // only for loadOptionsFromJson
    protected $optionsTree; // only for list with multi levels
    protected $optionsEntries;

    protected $linkedObjectName;
    protected $keywords;
    protected $queries;
    protected $ignoredDefault = [];

    protected const FIELD_LINKED_OBJECT = 1;
    public const FIELD_NAME = 6;
    protected const FIELD_KEYWORDS = 13;
    protected const FIELD_QUERIES = 15;

    public function __construct(array $values, ContainerInterface $services)
    {
        parent::__construct($values, $services);

        $this->name = $values[self::FIELD_NAME];
        $this->linkedObjectName = $values[self::FIELD_LINKED_OBJECT];
        $this->keywords = $values[self::FIELD_KEYWORDS];
        $this->queries = $values[self::FIELD_QUERIES];

        $this->options = [];
        $this->optionsUrls = [];
        $this->optionsEntries = null;

        $this->propertyName = $this->name;
    }

    public function loadOptionsFromList()
    {
        if (!empty($this->getLinkedObjectName())) {
            $list = $this->getService(ListManager::class)->getOne($this->getLinkedObjectName());
            $this->options = [];
            foreach ($list['nodes'] ?? [] as $node) {
                $this->loadOptionsFromListNode($node);
                if (isset($node['children']) && count($node['children']) > 0) {
                    $this->optionsTree = $list['nodes'];
                }
            }
            $this->dropDefaultOutsideOptions();
        }
    }

    /** Removes from the default every value the options do not offer, remembering them in ignoredDefault(). */
    protected function dropDefaultOutsideOptions(): void
    {
        if ($this->isEmpty($this->default)) {
            return;
        }
        $values = $this->defaultValues();
        $kept = array_values(array_filter($values, fn ($value) => array_key_exists($value, $this->options)));
        $this->ignoredDefault = array_values(array_diff($values, $kept));
        if (!empty($this->ignoredDefault)) {
            $this->default = empty($kept) ? null : implode(',', $kept);
        }
    }

    /** The values the default names. */
    protected function defaultValues(): array
    {
        return [trim((string)$this->default)];
    }

    /** Default values the form declares but the options do not offer. */
    public function ignoredDefault(): array
    {
        return $this->ignoredDefault;
    }

    // Recursively load options from list, in case the list is a tree (with children)
    private function loadOptionsFromListNode($node, $parentLabel = '')
    {
        $this->options[$node['id']] = $parentLabel . $node['label'];
        if (!empty($node['children'])) {
            foreach ($node['children'] as $childNode) {
                $this->loadOptionsFromListNode($childNode, "$parentLabel {$node['label']} ➤ ");
            }
        }
    }

    public function loadOptionsFromJson()
    {
        $params = $this->getService(ParameterBagInterface::class);
        $refreshCacheDuration = ($params->has('baz_external_service_time_cache_to_check_changes'))
            ? $params->get('baz_external_service_time_cache_to_check_changes')
            : 7200; // 2 hours by default
        $json = $this->getService(ExternalBazarService::class)->getJSONCachedUrlContent(
            $this->sanitizeUrlForEntries($this->getLinkedObjectName()),
            $refreshCacheDuration,
            isset($_GET['refresh']) && ($_GET['refresh'] === 'true') && $this->getService(Wiki::class)->UserIsAdmin(),
            'entries'
        );
        $entries = json_decode($json, true);
        $options = [];
        $this->optionsUrls = [];
        if (is_array($entries)) {
            foreach ($entries as $id => $entry) {
                if (!empty($entry['bf_titre'])) {
                    $options[$id] = $entry['bf_titre'];
                }
                if (!empty($entry['url'])) {
                    $this->optionsUrls[$id] = is_string($entry['url']) ? (LinkField::cleanUrl($entry['url']) ?? '') : '';
                }
            }
        }
        asort($options);
        $this->options = $options;
    }

    protected function loadOptionsFromJSONForm($JSONAddress): array
    {
        $json = $this->getService(ExternalBazarService::class)->getJSONCachedUrlContent($JSONAddress, 9000000);
        // do not refresh less than 99 days because cache defined by ExternalBazarService
        $form = json_decode($json, true);
        if (isset($form[0]['prepared'])) {
            foreach ($form[0]['prepared'] as $field) {
                // be carefull it is an array here
                if (isset($field['propertyname']) && ($field['propertyname'] == $this->getPropertyName())) {
                    $this->options = $field['options'] ?? [];

                    return $this->options;
                }
            }
        }
        $this->options = [];

        return $this->options;
    }

    public function loadOptionsFromEntries()
    {
        $this->options = $this->getService(EntryOptionsService::class)->titles($this->optionsSearchParams())
            ?? array_map(fn ($entry) => $entry['bf_titre'] ?? null, $this->optionsEntries());
        asort($this->options);
    }

    /** [tag => entry] of the entries the options come from, read once and only for a field that shows more than their titles. */
    protected function optionsEntries(): array
    {
        return $this->optionsEntries ??= $this->searchEntries();
    }

    /** The search parameters of the entries of the linked form the options are built from. */
    public function optionsSearchParams(): array
    {
        return [
            'queries' => $this->queries ?? '',
            'formsIds' => $this->getLinkedObjectName(),
            'keywords' => (!empty($this->keywords)) ? $this->keywords : '',
        ];
    }

    /** Search the entries of the linked form, the ones the options are built from. */
    protected function searchEntries(): array
    {
        return $this->getService(SearchManager::class)->search($this->optionsSearchParams(), true, true);
    }

    /** The address of the options of an entry picker, when the field offers more local entries than an input should list at once; null otherwise. */
    protected function entryPickerUrl(): ?string
    {
        $wiki = $this->getService(Wiki::class);
        $minimum = (int)($wiki->config['BAZ_ENTRY_PICKER_MIN_OPTIONS'] ?? 0);
        if ($this->isDistantJson || $minimum <= 0 || !is_numeric($this->getLinkedObjectName())) {
            return null;
        }
        $params = $this->optionsSearchParams();
        if (count($this->getService(EntryOptionsService::class)->options($params)) <= $minimum) {
            return null;
        }

        return $wiki->Href('', 'api/entries/options', array_filter([
            'form' => $params['formsIds'],
            'queries' => is_string($params['queries']) ? $params['queries'] : '',
            'keywords' => $params['keywords'],
        ], fn ($value) => $value !== ''), false);
    }

    /** The entry picker input: the chosen entries are in the page, the options come from entryPickerUrl(). */
    protected function renderEntryPicker(string $url, array $values, bool $multiple, array $extra = []): string
    {
        $chosen = $this->optionsAmong($values);

        return $this->render('@bazar/inputs/entry_picker.twig', array_merge([
            'url' => $url,
            'multiple' => $multiple,
            'chosen' => array_map(fn ($tag) => ['id' => $tag, 'title' => $chosen[$tag] ?? $tag], $values),
        ], $extra));
    }

    /** [tag => title] of the given entries among the options, searched alone while the options of a local form are not loaded. */
    protected function optionsAmong(array $tags): array
    {
        $tags = array_values(array_unique(array_filter(array_map('strval', $tags), fn ($tag) => $tag !== '')));
        if (!$tags) {
            return [];
        }
        if ($this->options !== null || $this->isDistantJson || !empty($this->keywords)) {
            return array_intersect_key($this->getOptions() ?? [], array_flip($tags));
        }
        $found = $this->getService(SearchManager::class)->search(
            ['queries' => $this->queries ?? '', 'formsIds' => $this->getLinkedObjectName(), 'tags' => $tags],
            true,
            true
        );

        return array_map(fn ($entry) => $entry['bf_titre'] ?? $entry['id_fiche'], $found);
    }

    /**
     * prepareJSON for RadioEntriField or SelectEntryField.
     */
    protected function prepareJSONEntryField()
    {
        $this->loadOptionsFromJson();
        if (
            preg_match('/^(.*\/\??)' // catch baseUrl
                . '(?:' // followed by
                . '\w*\/json&(?:.*)demand=entries(?:&.*)?' // json handler with demand = entries
                . '|api\/forms\/[0-9]*\/entries' // or api forms/{id}/entries
                . '|api\/entries\/[0-9]*' // or api entries/{id}
                . ')/', $this->name, $matches)
        ) {
            $this->baseUrl = $matches[1];
        } else {
            $this->baseUrl = $this->name;
        }
        $this->options = null;
    }

    public function getOptions()
    {
        return $this->options;
    }

    public function getOptionsTree()
    {
        return $this->optionsTree;
    }

    protected function getEntriesOptions()
    {
        // load options only when needed but not at construct to prevent infinite loops
        if (is_null($this->options)) {
            if ($this->isDistantJson) {
                $this->loadOptionsFromJson();
            } else {
                $this->loadOptionsFromEntries();
            }
        }

        return $this->options;
    }

    public function getLinkedObjectName()
    {
        return $this->linkedObjectName;
    }

    /**
     * check if the current class is EnumEntry.
     */
    public function isEnumEntryField(): bool
    {
        return false;
    }

    // change return of this method to keep compatible with php 7.3 (mixed is not managed)
    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        return array_merge(
            parent::jsonSerialize(),
            [
                'linkedObjectName' => $this->getLinkedObjectName(),
                'queries' => $this->queries,
                'options' => $this->getOptions(),
            ]
        );
    }

    /**
     * check existence of &fields=bf_titre,id_fiche,url in url when api.
     *
     * @return string $url
     */
    private function sanitizeUrlForEntries(string $url): string
    {
        // sanitize url
        $query = parse_url($url, PHP_URL_QUERY);
        if (!empty($query)) {
            $queries = explode('&', $query);
            if (substr($queries[0], 0, 3) === 'api') {
                foreach ($queries as $key => $elem) {
                    $extraction = explode('=', $elem, 2);
                    if ($extraction[0] === 'fields') {
                        $fields = explode(',', $extraction[1]);
                        $fields = $fields + ['id_fiche', 'bf_titre', 'url'];
                        $queries[$key] = 'fields=' . implode(',', $fields);
                    }
                }
                if (empty($fields)) {
                    $queries[] = 'fields=id_fiche,bf_titre,url';
                }
                $newQuery = implode('&', $queries);
                $url = str_replace($query, $newQuery, $url);
            }
        }

        return $url;
    }
}
