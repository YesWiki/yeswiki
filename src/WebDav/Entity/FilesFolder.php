<?php

namespace YesWiki\WebDav\Entity;

use Sabre\DAV\Collection;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use YesWiki\WebDav\Service\AttachedFiles;
use YesWiki\WebDav\Service\ContentFiles;

/** The pictures and other files attached to the wiki's pages. */
final class FilesFolder extends Collection
{
    public function __construct(private readonly AttachedFiles $files, private readonly ContentFiles $contents)
    {
    }

    public function getName(): string
    {
        return AttachedFiles::FOLDER;
    }

    /** @return list<StoredFile> */
    public function getChildren(): array
    {
        return $this->files->all();
    }

    public function getChild($name): StoredFile
    {
        return $this->files->find($name) ?? throw new NotFound($name);
    }

    public function childExists($name): bool
    {
        return $this->files->find($name) !== null;
    }

    /** @param resource|string|null $data */
    public function createFile($name, $data = null): ?string
    {
        $etag = $this->files->create($name, ContentFile::text($data));
        $this->contents->completeLinksTo($name);

        return $etag;
    }

    public function createDirectory($name): void
    {
        throw new Forbidden(_t('WEBDAV_NO_NEW_FOLDER'));
    }

    public function delete(): void
    {
        throw new Forbidden(_t('WEBDAV_NO_NEW_FOLDER'));
    }

    public function setName($name): void
    {
        throw new Forbidden(_t('WEBDAV_NO_NEW_FOLDER'));
    }
}
