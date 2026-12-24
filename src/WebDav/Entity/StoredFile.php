<?php

namespace YesWiki\WebDav\Entity;

use Sabre\DAV\File;
use YesWiki\WebDav\Service\AttachedFiles;

/** One attached file of the wiki. */
final class StoredFile extends File
{
    /** @param array<string, mixed> $body the stored body */
    public function __construct(
        private readonly AttachedFiles $files,
        public readonly string $tag,
        public readonly string $time,
        public readonly array $body,
    ) {
    }

    public function getName(): string
    {
        return $this->files->nameOf($this->tag, $this->body);
    }

    public function setName($name): void
    {
        $this->files->rename($this, $name);
    }

    /** @return resource */
    public function get()
    {
        return $this->files->read($this);
    }

    /** @param resource|string $data */
    public function put($data): ?string
    {
        return $this->files->replace($this, ContentFile::text($data));
    }

    public function delete(): void
    {
        $this->files->delete($this);
    }

    public function getSize(): int
    {
        return $this->files->sizeOf($this);
    }

    /** What changes with the bytes and not with the rights. */
    public function version(): string
    {
        return $this->tag . '-' . sha1((string)json_encode($this->body));
    }

    public function getETag(): string
    {
        return '"' . $this->version() . '"';
    }

    /** @return array{sha1: string, md5: string} */
    public function checksums(): array
    {
        return $this->files->checksums($this);
    }

    public function getContentType(): string
    {
        return $this->files->typeOf($this);
    }

    public function getLastModified(): ?int
    {
        return strtotime($this->time) ?: null;
    }
}
