<?php

namespace YesWiki\WebDav\Entity;

use Sabre\DAV\Collection;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use YesWiki\WebDav\Service\ContentFiles;

/** The forms the signed-in person may read: one folder of entries for each. */
final class FormsFolder extends Collection
{
    public function __construct(private readonly ContentFiles $files)
    {
    }

    public function getName(): string
    {
        return ContentFiles::FORMS;
    }

    /** @return list<ContentFolder> */
    public function getChildren(): array
    {
        return array_map($this->getChild(...), array_values(array_diff(array_map('strval', array_keys($this->files->folders())), [ContentFiles::PAGES])));
    }

    public function getChild($name): ContentFolder
    {
        if ($name === ContentFiles::PAGES || !isset($this->files->folders()[$name])) {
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

    public function delete(): void
    {
        throw new Forbidden(_t('WEBDAV_NO_NEW_FOLDER'));
    }

    public function setName($name): void
    {
        throw new Forbidden(_t('WEBDAV_NO_NEW_FOLDER'));
    }
}
