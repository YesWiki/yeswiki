<?php

namespace YesWiki\WebDav\Entity;

use Sabre\DAV\File;
use YesWiki\WebDav\Service\ContentFiles;

/** One page or entry as a Markdown file. */
final class ContentFile extends File
{
    private ?string $text = null;

    /** @param array<string, mixed> $body the stored body, in entry shape */
    public function __construct(
        private readonly ContentFiles $files,
        public readonly string $folder,
        public readonly string $tag,
        public readonly int $revision,
        public readonly string $time,
        public readonly array $body,
    ) {
    }

    public function getName(): string
    {
        return $this->files->fileName($this->tag);
    }

    public function setName($name): void
    {
        $this->files->rename($this, $name);
    }

    public function get(): string
    {
        return $this->text ??= $this->files->read($this);
    }

    /** @param resource|string $data */
    public function put($data): ?string
    {
        return $this->files->write($this, self::text($data));
    }

    public function delete(): void
    {
        $this->files->delete($this);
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

    /** @param resource|string|null $data */
    public static function text($data): string
    {
        return is_resource($data) ? (string)stream_get_contents($data) : (string)$data;
    }
}
