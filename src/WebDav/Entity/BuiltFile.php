<?php

namespace YesWiki\WebDav\Entity;

use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\File;
use YesWiki\WebDav\Service\BuiltFiles;

/** One list or one template as a Markdown file. */
final class BuiltFile extends File
{
    public function __construct(private readonly BuiltFiles $files, private readonly string $name, private readonly string $time)
    {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName($name): void
    {
        throw new Forbidden(_t('WEBDAV_FILE_KEEPS_ITS_NAME'));
    }

    public function get(): string
    {
        return (string)$this->files->read($this->name);
    }

    /** @param resource|string $data */
    public function put($data): string
    {
        $this->files->save($this->name, ContentFile::text($data));

        return $this->getETag();
    }

    public function delete(): void
    {
        $this->files->delete($this->name);
    }

    public function getSize(): int
    {
        return strlen($this->get());
    }

    public function getETag(): string
    {
        return '"' . sha1($this->get()) . '"';
    }

    /** @return array{sha1: string, md5: string} */
    public function checksums(): array
    {
        return ['sha1' => sha1($this->get()), 'md5' => md5($this->get())];
    }

    public function getContentType(): string
    {
        return 'text/markdown; charset=utf-8';
    }

    public function getLastModified(): ?int
    {
        return strtotime($this->time) ?: null;
    }
}
