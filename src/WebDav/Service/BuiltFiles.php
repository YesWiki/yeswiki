<?php

namespace YesWiki\WebDav\Service;

/** A folder whose Markdown files the wiki writes from what it stores otherwise: its lists, its templates. */
interface BuiltFiles
{
    public function folder(): string;

    /** Whether the signed-in person sees this folder. */
    public function isOffered(): bool;

    /** @return array<string, string> when each file the signed-in person may read last changed, by file name */
    public function names(): array;

    /** The text of that file, null when there is none the signed-in person may read. */
    public function read(string $name): ?string;

    /** Creates the file of that name, or changes it. */
    public function save(string $name, string $text): void;

    public function delete(string $name): void;
}
