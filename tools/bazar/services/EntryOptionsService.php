<?php
// The entries an entry field offers, as light rows [tag, title, details] sorted by title, cached in cache/ per search and reader until an entry changes.
// The entry picker input shows them all and filters them in the browser.

namespace YesWiki\Bazar\Service;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use YesWiki\Wiki;

class EntryOptionsService implements EventSubscriberInterface
{
    public const CACHE = 'cache/entry-options-';
    private const MAX_AGE = 86400;

    protected $wiki;
    protected $searchManager;
    protected $formManager;
    private $loaded = [];

    public static function getSubscribedEvents()
    {
        return [
            'entry.created' => 'clear',
            'entry.updated' => 'clear',
            'entry.deleted' => 'clear',
        ];
    }

    public function __construct(Wiki $wiki, SearchManager $searchManager, FormManager $formManager)
    {
        $this->wiki = $wiki;
        $this->searchManager = $searchManager;
        $this->formManager = $formManager;
    }

    /** Deletes every cached list of options. */
    public function clear(): void
    {
        $this->loaded = [];
        array_map(fn ($file) => @unlink($file), glob(self::CACHE . '*.json') ?: []);
    }

    /** The rows [tag, title, details] of the entries a search of one local form finds the current user may read. */
    public function options(array $params): array
    {
        $this->json($params);

        return $this->loaded[$this->path($params)];
    }

    /** [tag => title] of the entries a search of one local form finds the current user may read, never from cache/; null when the title of each entry has to be worked out alone. */
    public function titles(array $params): ?array
    {
        $formId = (string)($params['formsIds'] ?? '');
        if (!is_numeric($formId) || !empty($this->wiki->translationLanguages()) || $this->readableFields($formId, ['bf_titre']) === []) {
            return null;
        }

        return array_map(fn ($values) => $values['bf_titre'], $this->searchManager->searchColumns($params, ['bf_titre']));
    }

    /** The JSON of the options of a search, from the cache when it is younger than a day. */
    public function json(array $params): string
    {
        $file = $this->path($params);
        if (!isset($this->loaded[$file]) && is_file($file) && filemtime($file) > time() - self::MAX_AGE) {
            $rows = json_decode((string)file_get_contents($file), true);
            if (is_array($rows)) {
                $this->loaded[$file] = $rows;
            }
        }
        if (!isset($this->loaded[$file])) {
            $this->loaded[$file] = $this->search($params);
            $this->store($file, json_encode($this->loaded[$file]));
        }

        return json_encode($this->loaded[$file]);
    }

    /** The cache file of a search for the current user, whose name and groups the read rights depend on. */
    private function path(array $params): string
    {
        $reader = $this->wiki->GetUser() ? [$this->wiki->GetUserName(), $this->userGroups()] : null;

        return self::CACHE . md5(json_encode([$params, $reader, $this->wiki->UserIsAdmin()])) . '.json';
    }

    /** The rows of the options, sorted by title. */
    private function search(array $params): array
    {
        $details = $this->readableFields((string)$params['formsIds'], (array)($this->wiki->config['BAZ_ENTRY_PICKER_DETAIL_FIELDS'] ?? []));
        $titled = $this->readableFields((string)$params['formsIds'], ['bf_titre']) !== [];
        $rows = [];
        foreach ($this->searchManager->searchColumns($params, array_merge(['bf_titre'], $details)) as $tag => $values) {
            $detail = implode(' ', array_filter(array_map(fn ($field) => trim((string)$values[$field]), $details)));
            $rows[] = [(string)$tag, $titled ? (string)($values['bf_titre'] ?? $tag) : (string)$tag, $detail];
        }
        $keys = array_map(fn ($row) => $this->sortKey($row[1]), $rows);
        uksort($rows, fn ($a, $b) => strnatcasecmp($keys[$a], $keys[$b]));

        return array_values($rows);
    }

    /** A title without accents nor the punctuation or spaces it may start with, to sort on. */
    private function sortKey(string $title): string
    {
        return preg_replace('/^[^\p{L}\p{N}]+/u', '', removeAccents($title));
    }

    /** The fields among $names a form has and the current user may read on an entry they do not own. */
    private function readableFields(string $formId, array $names): array
    {
        $names = array_filter($names, fn ($name) => is_string($name) && preg_match('/^\w+$/', $name));

        return array_values(array_filter($names, function ($name) use ($formId) {
            $field = $this->formManager->findFieldFromNameOrPropertyName($name, $formId);

            return $field && ($this->wiki->UserIsAdmin() || $field->canRead(['id_fiche' => ' ']));
        }));
    }

    /** The groups the current user belongs to. */
    private function userGroups(): array
    {
        $groups = array_values(array_filter($this->wiki->GetGroupsList(), fn ($group) => $this->wiki->UserIsInGroup($group, null, false)));
        sort($groups);

        return $groups;
    }

    /** Writes a cache file through a temporary one, and deletes the option lists older than a day. */
    private function store(string $file, string $content): void
    {
        foreach (glob(self::CACHE . '*.json') ?: [] as $old) {
            if (filemtime($old) < time() - self::MAX_AGE) {
                @unlink($old);
            }
        }
        $temporary = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temporary, $content) === false || !@rename($temporary, $file)) {
            @unlink($temporary);
        }
    }
}
