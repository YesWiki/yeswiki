<?php

namespace YesWiki\WebDav\Entity;

use Sabre\DAV\Collection;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use YesWiki\WebDav\Service\AttachedFiles;
use YesWiki\WebDav\Service\ContentFiles;

/** The root folder: one folder for the pages, one for the attached files, one per form. */
final class Vault extends Collection
{
    public function __construct(private readonly ContentFiles $files, private readonly AttachedFiles $attached)
    {
    }

    public function getName(): string
    {
        return 'dav';
    }

    /** @return list<Collection> */
    public function getChildren(): array
    {
        return array_map($this->getChild(...), [...array_map('strval', array_keys($this->files->folders())), AttachedFiles::FOLDER]);
    }

    public function getChild($name): Collection
    {
        if ($name === AttachedFiles::FOLDER) {
            return new FilesFolder($this->attached, $this->files);
        }
        if (!isset($this->files->folders()[$name])) {
            throw new NotFound($name);
        }

        return new ContentFolder($this->files, $name);
    }

    public function createDirectory($name): void
    {
        throw new Forbidden(_t('WEBDAV_NO_NEW_FOLDER'));
    }

    public function createFile($name, $data = null): never
    {
        throw new Forbidden(_t('WEBDAV_FILE_OUTSIDE_A_FOLDER'));
    }
}
