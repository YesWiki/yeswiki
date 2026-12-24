<?php

namespace YesWiki\Content\Service;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Field\FileField;
use YesWiki\Files\Service\ImageShrinker;
use YesWiki\Files\Service\RemoteImageCache;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Search\Service\SearchIndexer;

/** The pictures and files that entries hold by name in files/ become File Content, with their entry's owner and readers. */
class EntryUploads
{
    /** On a file, the name it had in files/, which an import compares with what its source sends. */
    public const FORMER_NAME = 'https://yeswiki.net/vocabulary/former-upload';

    /** What an import puts before the name of a file it downloads: the sha1 of its address. */
    private const DOWNLOADED = '/^[0-9a-f]{40}_(?=[^.])/';

    private const ROWS = 500;

    private const NAMES = 200;

    public function __construct(
        private readonly DbService $db,
        private readonly FormManager $forms,
        private readonly PageManager $pages,
        private readonly FileManager $files,
        private readonly AclService $acls,
        private readonly Storage $storage,
        private readonly UrlFormatter $urls,
        private readonly ParameterBagInterface $params,
        private readonly TripleStore $triples,
        private readonly SearchIndexer $index,
        private readonly ImageShrinker $shrinker,
    ) {
    }

    /**
     * Moves them all, or those of some entries.
     *
     * @param list<string>|null $onlyTags
     * @param bool              $onlyDownloads whether what no import downloaded also stays in files/
     *
     * @return array{files: int, entries: list<string>, kept: list<string>, missing: list<string>, restricted: list<string>, failed: list<string>} `kept` are the uploads something else still names
     */
    public function becomeFiles(?array $onlyTags = null, bool $onlyDownloads = false, ?string $uploadPath = null): array
    {
        $config = $this->params->get('attach_config');
        $uploadPath ??= rtrim((string)(is_array($config) ? $config['upload_path'] ?? '' : ''), '/') ?: 'files';
        $report = ['files' => 0, 'entries' => [], 'kept' => [], 'missing' => [], 'restricted' => [], 'failed' => []];
        $created = [];
        $moved = [];
        foreach ($onlyTags ?? $this->pages->tagsOfType(PageType::ENTRY) as $tag) {
            $entry = $this->pages->getOne($tag, null, false, true) ?? [];
            $names = [];
            foreach ($this->uploadsOf($entry['body'] ?? []) as [$field, $name]) {
                $property = (string)$field->getPropertyName();
                $path = $this->pathOf($uploadPath, $tag, $name);
                if ($path === null) {
                    $report['missing'][] = "{$tag}: {$name}";
                } elseif (!in_array(trim((string)$field->getReadAccess()), ['', '*'], true)) {
                    $report['restricted'][] = "{$tag}: {$name}";
                } else {
                    $key = implode("\0", [$path, $entry['owner'], $this->acls->load($tag, 'read')['list'] ?? '']);
                    $created[$key] ??= $this->create($path, $name, self::originalName($name, $tag, $property), $tag, (string)$entry['owner']);
                    if ($created[$key] === '') {
                        $report['failed'][] = $path;
                    } else {
                        $names[$property][$name] = $this->urls->href('', 'api/files/' . rawurlencode($created[$key]) . '/download', [], false);
                        $moved[$path] = $name;
                    }
                }
            }
            if ($names !== []) {
                $this->rename($tag, $names);
                $report['entries'][] = $tag;
            }
            $this->pages->forget($tag);
        }
        $report['files'] = count(array_filter($created));
        $stillNamed = $this->stillNamed(array_values(array_unique($moved)));
        $gone = [];
        foreach ($moved as $path => $name) {
            if (isset($stillNamed[$name]) || ($onlyDownloads && preg_match(self::DOWNLOADED, $name) !== 1)) {
                $report['kept'][] = $path;
            } else {
                $this->storage->delete($path);
                foreach ([$name, LegacyAttachments::recoverOriginalFilename($name, null) ?? $name] as $shown) {
                    $gone[pathinfo($shown, PATHINFO_FILENAME)] = true;
                }
            }
        }
        $this->deleteCopiesOf($gone);
        $this->index->enqueue($report['entries']);

        return $report;
    }

    /** The name in files/ that one of this wiki's addresses replaced, or the value as it is. */
    public function formerName(string $value): string
    {
        return str_starts_with($value, $this->urls->getBaseUrl()) && preg_match('~api/files/([^/?&]+)/download~', $value, $file) === 1
            ? $this->triples->getOne(rawurldecode($file[1]), self::FORMER_NAME, '', '') ?? $value
            : $value;
    }

    /** The former name of a file of this wiki that starts that way. */
    public function formerNameStarting(string $start): ?string
    {
        return $this->triples->getMatching(null, self::FORMER_NAME, $start . '%', '=', '=', 'LIKE')[0]['value'] ?? null;
    }

    /** The name a person gave the file, without what the field put around it. */
    public static function originalName(string $name, string $tag, string $property): string
    {
        $name = LegacyAttachments::recoverOriginalFilename($name, null) ?? rtrim($name, '_');
        $name = (string)preg_replace(self::DOWNLOADED, '', $name);
        foreach ([$tag . '_', $property . '_'] as $prefix) {
            if (str_starts_with($name, $prefix) && !str_starts_with(substr($name, strlen($prefix)), '.')) {
                $name = substr($name, strlen($prefix)) ?: $name;
            }
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array{0: FileField, 1: string}>
     */
    private function uploadsOf(array $body): array
    {
        $form = (string)($body['form_id'] ?? '');
        $uploads = [];
        foreach ($form === '' ? [] : ($this->forms->getOne($form)['prepared'] ?? []) as $field) {
            $name = $field instanceof FileField ? ($body[$field->getPropertyName()] ?? null) : null;
            if ($field instanceof FileField && is_string($name) && trim($name) !== '' && !RemoteImageCache::isRemote($name)
                && !str_contains($name, '/') && !str_starts_with($name, "defaultimage{$form}_") && !FileManager::hasExecutableExtension($name)) {
                $uploads[] = [$field, $name];
            }
        }

        return $uploads;
    }

    private function pathOf(string $uploadPath, string $tag, string $name): ?string
    {
        foreach (["{$uploadPath}/{$name}", "{$uploadPath}/{$tag}/{$name}"] as $path) {
            if ($this->storage->fileExists($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Copies the bytes and writes the File Content; its tag, '' when it could not be. */
    private function create(string $path, string $formerName, string $name, string $entry, string $owner): string
    {
        try {
            [$name, $stored] = $this->store($path, $name);
            $kept = FileManager::STORAGE_DIR . '/' . $stored;
            $type = $this->storage->withLocalCopy($kept, static fn (string $local) => mime_content_type($local) ?: 'application/octet-stream');
            $tag = (string)$this->files->create($name, $stored, $entry, $this->storage->fileSize($kept), (string)$type)['tag'];
        } catch (\Throwable) {
            return '';
        }
        $this->pages->setOwner($tag, $owner);
        $this->triples->create($tag, self::FORMER_NAME, $formerName, '', '');

        return $tag;
    }

    /**
     * Keeps the bytes among the wiki's files, a JPEG or PNG picture as the WebP that an upload in a form makes of it.
     *
     * @return array{0: string, 1: string} the file's name and the one it is stored under
     */
    private function store(string $path, string $name): array
    {
        if ($this->params->get('image-upload-format') === 'image/webp' && $this->shrinker->isConvertible($path)) {
            @ini_set('memory_limit', '2G');
            $webp = pathinfo($name, PATHINFO_FILENAME) . '.webp';
            $stored = $this->files->suggestFreeFilename($this->files->sanitizeFilename($webp));
            if ($this->shrinker->shrink($path, FileManager::STORAGE_DIR . '/' . $stored, (int)$this->number('image-upload-max-width'), (int)$this->number('image-upload-max-height'), (int)round($this->number('image-upload-quality') * 100))) {
                return [$webp, $stored];
            }
        }
        $stored = $this->files->suggestFreeFilename($this->files->sanitizeFilename($name));
        $this->storage->copy($path, FileManager::STORAGE_DIR . '/' . $stored);

        return [$name, $stored];
    }

    private function number(string $key): float
    {
        $value = $this->params->get($key);

        return is_numeric($value) ? (float)$value : 0.0;
    }

    /**
     * Writes the new address in every revision of an entry that holds the name.
     *
     * @param array<string, array<string, string>> $names property => name => address
     */
    private function rename(string $tag, array $names): void
    {
        $pages = $this->db->prefixTable('pages');
        foreach ($this->db->loadAll("SELECT id, body FROM {$pages} WHERE tag = ?", [$tag]) as $row) {
            $body = $was = PageBody::decode((string)$row['body']);
            foreach ($names as $property => $addresses) {
                $value = $body[$property] ?? null;
                $body[$property] = is_string($value) ? $addresses[$value] ?? $value : $value;
            }
            $body = array_filter($body, static fn (string|int $key): bool => array_key_exists($key, $was), ARRAY_FILTER_USE_KEY);
            if ($body !== $was) {
                $this->db->query("UPDATE {$pages} SET body = ? WHERE id = ?", [PageBody::encode($body), (string)$row['id']]);
            }
        }
    }

    /** @param array<string, true> $names without their extension; their resized copies would stay public */
    private function deleteCopiesOf(array $names): void
    {
        foreach ($names === [] ? [] : $this->storage->files('cache', true) as $copy) {
            $of = preg_match('/^(?:image_\d+[x_]\d+_)?(.+?)(?:_(?:vignette|cropped)_\d+_\d+.*)?\.\w+$/', basename($copy), $found) === 1 ? $found[1] : '';
            if (isset($names[$of])) {
                $this->storage->delete($copy);
            }
        }
    }

    /**
     * Those names that a setting or a content other than a file still holds, in any revision or in the trash.
     *
     * @param list<string> $names
     *
     * @return array<string, true>
     */
    private function stillNamed(array $names): array
    {
        $patterns = array_map(
            static fn (array $some): string => '~' . implode('|', array_map(static fn (string $name): string => preg_quote($name, '~'), $some)) . '~',
            array_chunk($names, self::NAMES)
        );
        $found = [];
        $search = static function (string $text) use ($patterns, &$found): void {
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $text, $matches);
                $found += array_fill_keys($matches[0], true);
            }
        };
        $search((string)json_encode($this->params->all(), PageBody::JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR));
        $last = 0;
        $type = $this->db->quoteIdentifier('type');
        while ($patterns !== [] && $rows = $this->db->loadAll("SELECT id, body, metadata FROM {$this->db->prefixTable('pages')} WHERE id > ? AND ({$type} IS NULL OR {$type} <> ?) ORDER BY id LIMIT " . self::ROWS, [$last, PageType::FILE])) {
            foreach ($rows as $row) {
                $search($row['body'] . "\n" . $row['metadata']);
                $last = (int)$row['id'];
            }
        }

        return $found;
    }
}
