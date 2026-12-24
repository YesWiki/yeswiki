<?php

namespace YesWiki\WebDav\Entity;

use Sabre\DAV\Collection;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use YesWiki\WebDav\Service\AttachedFiles;
use YesWiki\WebDav\Service\BuiltFiles;
use YesWiki\WebDav\Service\ContentFiles;

/** The root folder: one folder for the pages, one for the forms, one for the lists, one for the templates, one for the attached files. */
final class Vault extends Collection
{
    /** @param list<BuiltFiles> $built */
    public function __construct(private readonly ContentFiles $files, private readonly AttachedFiles $attached, private readonly array $built = [])
    {
    }

    public function getName(): string
    {
        return 'dav';
    }

    /** @return list<Collection> */
    public function getChildren(): array
    {
        return array_map($this->getChild(...), [ContentFiles::PAGES, ContentFiles::FORMS, ...array_keys($this->offered()), AttachedFiles::FOLDER]);
    }

    public function getChild($name): Collection
    {
        return match ($name) {
            ContentFiles::PAGES => new ContentFolder($this->files, $name),
            ContentFiles::FORMS => new FormsFolder($this->files),
            AttachedFiles::FOLDER => new FilesFolder($this->attached, $this->files),
            default => new BuiltFolder($this->offered()[$name] ?? throw new NotFound($name)),
        };
    }

    /** @return array<string, BuiltFiles> the folders the signed-in person sees, by name */
    private function offered(): array
    {
        $offered = [];
        foreach ($this->built as $files) {
            if ($files->isOffered()) {
                $offered[$files->folder()] = $files;
            }
        }

        return $offered;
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
