<?php

namespace YesWiki\WebDav\Entity;

use Sabre\DAV\Collection;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use YesWiki\WebDav\Service\BuiltFiles;

/** The lists or the templates, as Markdown files. */
final class BuiltFolder extends Collection
{
    public function __construct(private readonly BuiltFiles $files)
    {
    }

    public function getName(): string
    {
        return $this->files->folder();
    }

    /** @return list<BuiltFile> */
    public function getChildren(): array
    {
        $files = [];
        foreach ($this->files->names() as $name => $time) {
            $files[] = new BuiltFile($this->files, (string)$name, $time);
        }

        return $files;
    }

    public function getChild($name): BuiltFile
    {
        return new BuiltFile($this->files, $name, $this->files->names()[$name] ?? throw new NotFound($name));
    }

    public function childExists($name): bool
    {
        return isset($this->files->names()[$name]);
    }

    /** @param resource|string|null $data */
    public function createFile($name, $data = null): string
    {
        $this->files->save($name, ContentFile::text($data));

        return $this->getChild($name)->getETag();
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
