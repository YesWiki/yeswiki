<?php

namespace YesWiki\WebDav\Service;

use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\ServiceUnavailable;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\SuggestedFiles;
use YesWiki\Content\Service\Trash;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Entity\Event;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\WebDav\Entity\StoredFile;

/** The wiki's attached files as a folder. A file sent here stays its owner's until a page shows it, then takes that page's readers. */
class AttachedFiles implements EventSubscriberInterface
{
    public const FOLDER = 'files';

    public function __construct(
        private readonly FileManager $files,
        private readonly PageManager $pages,
        private readonly ReadableRows $rows,
        private readonly FileNames $names,
        private readonly SuggestedFiles $suggested,
        private readonly Trash $trash,
        private readonly Storage $storage,
        private readonly AclService $acls,
        private readonly AuthenticationService $authentication,
        private readonly HibernationService $hibernation,
        private readonly UrlFormatter $urls,
    ) {
    }

    /** @return array<string, string> */
    public static function getSubscribedEvents(): array
    {
        return ['page.created' => 'openShown', 'page.updated' => 'openShown'];
    }

    /** Gives the files a saved Content shows the readers of that Content, when their owner had only sent them. */
    public function openShown(Event $event): void
    {
        $saved = $event->getData();
        foreach (SuggestedFiles::mentioned([$saved['data']['body'] ?? '']) as $tag) {
            if (!empty($this->names->notes($tag)['held']) && $this->acls->isOwner($tag)) {
                $this->suggested->open([$tag], (string)$saved['id']);
                $this->names->note($tag, ['held' => null]);
            }
        }
    }

    /** @return list<StoredFile> */
    public function all(): array
    {
        $waiting = $this->suggested->all();

        return array_map($this->fileOf(...), array_values(array_filter(
            $this->rows->ofType(PageType::FILE),
            static fn (array $row): bool => !isset($waiting[$row['tag']]) && !empty($row['body']['stored_filename'])
        )));
    }

    /** The file of that name, null when there is none the signed-in person may read. */
    public function find(string $name): ?StoredFile
    {
        $tag = $this->tagOf($name);

        return $tag !== null && $this->acls->hasAccess('read', $tag) && $this->suggested->waiting($tag) === null ? $this->current($tag) : null;
    }

    /** @param array<string, mixed> $body */
    public function nameOf(string $tag, array $body): string
    {
        return (string)($this->names->notes($tag)['file'] ?? self::ownName($tag, $body));
    }

    /** The name of the file at one of the wiki's download addresses, null when this person cannot read it. */
    public function nameAt(string $url): ?string
    {
        if (preg_match('~^' . $this->addresses() . '(?:[?&]|$)~', $url, $found) !== 1) {
            return null;
        }
        $tag = rawurldecode($found[1]);
        $file = $this->files->isFileTag($tag) ? $this->current($tag) : null;

        return $file !== null && $this->find($file->getName())?->tag === $tag ? $file->getName() : null;
    }

    /** @return resource */
    public function read(StoredFile $file)
    {
        return $this->storage->readStream($this->files->getPhysicalPath($file->tag) ?? throw new NotFound($file->getName()));
    }

    /** An SVG is cleaned as it is stored, so only its file knows its size. */
    public function sizeOf(StoredFile $file): int
    {
        $path = str_starts_with($this->typeOf($file), 'image/svg') ? $this->files->getPhysicalPath($file->tag) : null;

        return $path === null ? (int)($file->body['size'] ?? 0) : $this->storage->fileSize($path);
    }

    public function typeOf(StoredFile $file): string
    {
        return FileManager::servedMimeType((string)($file->body['mime_type'] ?? ''));
    }

    /** @return array{sha1: string, md5: string} read once for each version of the file */
    public function checksums(StoredFile $file): array
    {
        $kept = $this->names->notes($file->tag)['sums'] ?? null;
        if (($kept['version'] ?? null) !== $file->version()) {
            $sha1 = hash_init('sha1');
            $md5 = hash_init('md5');
            $bytes = $this->read($file);
            while (!feof($bytes)) {
                $part = (string)fread($bytes, 1 << 20);
                hash_update($sha1, $part);
                hash_update($md5, $part);
            }
            fclose($bytes);
            $kept = ['version' => $file->version(), 'sha1' => hash_final($sha1), 'md5' => hash_final($md5)];
            $this->names->note($file->tag, ['sums' => $kept]);
        }

        return ['sha1' => $kept['sha1'], 'md5' => $kept['md5']];
    }

    /** Adds a file; its etag. */
    public function create(string $name, string $bytes): ?string
    {
        $name = $this->usable($name);
        if (!$this->acls->hasAccess('write', FileNames::slug($name))) {
            throw new Forbidden(_t('BAZ_ERROR_EDIT_UNAUTHORIZED'));
        }
        $restored = $this->restoreFromTrash($name);
        if ($restored !== null) {
            return $this->replace($restored, $bytes);
        }
        $stored = $this->received($name, $bytes, $this->files->storeUpload(...));
        $created = $this->files->create($name, $stored['stored_filename'], '', $stored['size'], $stored['mime_type'], SuggestedFiles::CLOSED);
        $this->names->note((string)$created['tag'], ['file' => $name, 'held' => true]);

        return $this->current((string)$created['tag'])?->getETag();
    }

    /** Puts other bytes in a file, which keeps its address; its etag. */
    public function replace(StoredFile $file, string $bytes): ?string
    {
        $this->refuseUnlessTheirs($file);
        if ($file->getSize() !== strlen($bytes) || $this->checksums($file)['sha1'] !== sha1($bytes)) {
            $this->received($file->getName(), $bytes, fn (UploadedFile $upload) => $this->files->replace($file->tag, $upload));
        }

        return $this->current($file->tag)?->getETag();
    }

    public function rename(StoredFile $file, string $name): void
    {
        $this->refuseUnlessTheirs($file);
        $name = $this->usable($name);
        if (FileManager::extensionOf($name) !== FileManager::extensionOf($file->getName())) {
            throw new Forbidden(_t('WEBDAV_FILE_KEEPS_ITS_TYPE'));
        }
        if ($this->tagOf($name) !== null) {
            throw new Conflict(_t('BAZ_ENTRY_TAG_ALREADY_USED', ['tag' => $name]));
        }
        $this->names->note($file->tag, ['file' => $name]);
    }

    /** Sends a file to the trash. */
    public function delete(StoredFile $file): void
    {
        $this->refuseUnlessTheirs($file);
        $this->trash->trash($file->tag);
        $this->names->startNewRequest();
    }

    /** Points a text at the files' copies in this folder rather than at their addresses, from a file that many folders deep. */
    public function linksForFiles(string $text, int $depth = 1): string
    {
        return (string)preg_replace_callback('~' . FileNames::CODE . '\]\((' . $this->addresses() . ')\)~su', function (array $match) use ($depth): string {
            $name = $this->nameAt($match[1]);

            return $name === null ? $match[0] : '](' . str_repeat('../', $depth) . self::FOLDER . '/' . FileNames::inLink($name) . ')';
        }, $text);
    }

    /**
     * Points a text at the files' addresses: `![[photo.png]]`, `![](../files/photo.png)`, `[text](doc.pdf)`.
     *
     * @return array{0: string, 1: list<string>} the text, and the names of the files the wiki does not have yet
     */
    public function linksForWiki(string $text): array
    {
        $missing = [];
        $text = (string)preg_replace_callback('~' . FileNames::CODE . '(!?)\[\[([^\]\n|#\\\\]+)(?:\\\\?\|([^\]\n]+))?\]\]~su', function (array $match) use (&$missing): string {
            $url = $this->urlOf($match[2], $missing);
            $name = basename(trim($match[2]));
            $label = isset($match[3]) && preg_match('/^\d+(x\d+)?$/', $match[3]) !== 1 ? trim($match[3]) : $name;
            $isShown = $match[1] !== '' && FileManager::familyOf('', $name) === 'image';

            return $url === null ? $match[0] : ($isShown ? '!' : '') . "[{$label}]({$url})";
        }, $text);
        $text = (string)preg_replace_callback('~' . FileNames::CODE . '\]\((?:<([^>\n:]+)>|([^)\s:#?]+))\)~su', function (array $match) use (&$missing): string {
            $url = $this->urlOf(rawurldecode($match[1] !== '' ? $match[1] : $match[2]), $missing);

            return $url === null ? $match[0] : "]({$url})";
        }, $text);

        return [$text, array_values(array_unique($missing))];
    }

    /** @param list<string> $missing */
    private function urlOf(string $path, array &$missing): ?string
    {
        $name = FileNames::normalized(basename(trim($path)));
        if (!$this->names->isFile($name)) {
            return null;
        }
        $file = $this->find($name);
        if ($file === null) {
            $missing[] = $name;

            return null;
        }

        return $this->addressOf($file);
    }

    /** The file a property names, however its editor writes it: `[[photo.png]]`, `![](../files/photo.png)` or a bare name; its address, or its name when the wiki does not have it. */
    public function addressIn(string $written): string
    {
        $written = trim($written);
        if ($written === '' || preg_match('~^https?://~i', $written) === 1) {
            return $written;
        }
        $path = match (true) {
            preg_match('/^!?\[\[([^\]|#]+)(?:\|[^\]]*)?\]\]$/', $written, $found) === 1 => $found[1],
            preg_match('/^!?\[[^\]]*\]\(<?([^)>]+)>?\)$/', $written, $found) === 1 => rawurldecode($found[1]),
            default => $written,
        };
        $name = FileNames::normalized(basename(trim($path)));
        $file = $this->find($name);

        return $file === null ? $name : $this->addressOf($file);
    }

    private function addressOf(StoredFile $file): string
    {
        return $this->urls->href('', 'api/files/' . rawurlencode($file->tag) . '/download', [], false);
    }

    /** The pattern of a download address of this wiki, its tag captured. */
    private function addresses(): string
    {
        $base = explode('api/files', $this->urls->href('', 'api/files', [], false))[0];

        return preg_quote(rtrim($base, '?'), '~') . '\??api/files/([^/?&)\s]+)/download';
    }

    private function tagOf(string $name): ?string
    {
        $name = FileNames::normalized($name);
        $noted = $this->names->tagWith('file', $name);
        if ($noted !== null && $this->files->isFileTag($noted)) {
            return $noted;
        }
        $tag = pathinfo($name, PATHINFO_FILENAME);
        $file = $this->files->isFileTag($tag) ? $this->current($tag) : null;

        return $file?->getName() === $name ? $tag : null;
    }

    private function current(string $tag): ?StoredFile
    {
        $page = $this->pages->getOne($tag, null, false, true);

        return $page === null ? null : $this->fileOf($page);
    }

    /** @param array<string, mixed> $row */
    private function fileOf(array $row): StoredFile
    {
        return new StoredFile($this, (string)$row['tag'], (string)$row['time'], $row['body']);
    }

    /** @param array<string, mixed> $body */
    private static function ownName(string $tag, array $body): string
    {
        return rtrim($tag . '.' . FileManager::extensionOf((string)($body['original_filename'] ?? '')), '.');
    }

    private function usable(string $name): string
    {
        $this->refuseWhileHibernated();
        $name = FileNames::normalized($name);
        if (str_starts_with($name, '.') || str_ends_with(strtolower($name), FileNames::EXTENSION) || FileManager::extensionOf($name) === '') {
            throw new Forbidden(_t('WEBDAV_FILES_ONLY'));
        }

        return $name;
    }

    private function refuseUnlessTheirs(StoredFile $file): void
    {
        $this->refuseWhileHibernated();
        if (!$this->acls->isAdmin() && !$this->acls->isOwner($file->tag)) {
            throw new Forbidden(_t('WEBDAV_FILE_NOT_YOURS'));
        }
    }

    private function refuseWhileHibernated(): void
    {
        if ($this->hibernation->isWikiHibernated()) {
            throw new ServiceUnavailable(_t('WIKI_IN_HIBERNATION'));
        }
    }

    /**
     * Hands bytes to the wiki as if a form had sent them, so that they meet the same refusals.
     *
     * @template T
     *
     * @param callable(UploadedFile): T $store
     *
     * @return T
     */
    private function received(string $name, string $bytes, callable $store): mixed
    {
        $held = tmpfile() ?: throw new \RuntimeException('no temporary file');
        fwrite($held, $bytes);
        fflush($held);
        try {
            return $store(new UploadedFile(stream_get_meta_data($held)['uri'] ?? '', $name, null, null, true));
        } catch (\InvalidArgumentException $refused) {
            throw new BadRequest($refused->getMessage(), 0, $refused);
        } finally {
            fclose($held);
        }
    }

    /** The file of that name this person deleted, back with its address: some clients rename or save by deleting first. */
    private function restoreFromTrash(string $name): ?StoredFile
    {
        foreach ($this->trash->list($this->authentication->getLoggedUserName()) as $item) {
            if ($item['type'] !== PageType::FILE) {
                continue;
            }
            $notes = json_decode((string)(array_column($this->trash->record($item['tag'])['triples'] ?? [], 1, 0)[FileNames::PROPERTY] ?? ''), true);
            if (($notes['file'] ?? $item['tag'] . '.' . FileManager::extensionOf($name)) !== $name || !$this->trash->restore($item['tag'])) {
                continue;
            }
            $this->names->startNewRequest();
            $file = $this->current($item['tag']);
            if ($file?->getName() === $name) {
                return $file;
            }
            $this->trash->trash($item['tag']);
            $this->names->startNewRequest();
        }

        return null;
    }
}
