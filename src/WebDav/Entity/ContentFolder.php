<?php

namespace YesWiki\WebDav\Entity;

use Sabre\DAV\Collection;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use YesWiki\WebDav\Service\ContentFiles;

/** The pages, or the entries of one form, as Markdown files. */
final class ContentFolder extends Collection
{
    public function __construct(private readonly ContentFiles $files, private readonly string $name)
    {
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return list<ContentFile> */
    public function getChildren(): array
    {
        return $this->files->all($this->name);
    }

    public function getChild($name): ContentFile
    {
        return $this->files->find($this->name, $name) ?? throw new NotFound($name);
    }

    public function childExists($name): bool
    {
        return $this->files->find($this->name, $name) !== null;
    }

    /** @param resource|string|null $data */
    public function createFile($name, $data = null): ?string
    {
        return $this->files->create($this->name, $name, ContentFile::text($data));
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
