<?php

namespace YesWiki\Render\SiteExport;

use YesWiki\Files\Service\LocalFiles;

/** The folder a site is exported to, and the list of what the export itself put there. */
final class ExportFolder
{
    public const MANIFEST = '.yeswiki-export.json';
    private const WRITING = '.yeswiki-export.writing';

    /** @var array<string, true> every file this export or an earlier one wrote */
    private array $known = [];

    /** @var array<string, list<string>> page => the addresses of the files it used at the last export */
    private array $filesOfPages = [];

    /** @var array<string, true> */
    private array $wanted = [];

    private int $written = 0;

    public function __construct(private readonly string $root, private readonly LocalFiles $files)
    {
        $manifest = $root . '/' . self::MANIFEST;
        if (!$files->isFile($manifest)) {
            if ($files->exists($root) && (!$files->isDirectory($root) || $files->entriesIn($root) !== [])) {
                throw new SiteExportException("$root is not empty and holds no earlier export: nothing was written.");
            }
            if (!$files->makeDirectory($root) || !$files->writeAtomically($manifest, '{"files": [], "pages": {}}')) {
                throw new SiteExportException("$root cannot be written to.");
            }
        }
        $stored = json_decode($files->read($manifest), true);
        if (!is_array($stored) || !is_array($stored['files'] ?? null) || !is_array($stored['pages'] ?? null)) {
            throw new SiteExportException("$manifest cannot be read: the export cannot tell which files are its own.");
        }
        $interrupted = array_filter(explode("\n", $files->read($root . '/' . self::WRITING)), static fn (string $path): bool => $path !== '');
        $this->known = array_fill_keys([...$stored['files'], ...$interrupted], true);
        $this->filesOfPages = $stored['pages'];
    }

    /** Writes one file of the site, unless it already says the same. */
    public function put(string $path, string $contents): void
    {
        $target = $this->target($path);
        $this->wanted[$path] = true;
        if ($this->files->isFile($target) && $this->files->read($target) === $contents) {
            $this->remember($path);

            return;
        }
        $this->remember($path);
        if (!$this->files->makeDirectory(dirname($target)) || !$this->files->writeAtomically($target, $contents)) {
            throw new SiteExportException("$target could not be written.");
        }
        $this->written++;
    }

    /** Keeps a file of the last export as it is, and says whether there was one. */
    public function keep(string $path): bool
    {
        if (!isset($this->known[$path]) || !$this->files->isFile($this->target($path))) {
            return false;
        }

        return $this->wanted[$path] = true;
    }

    /** @return list<string> */
    public function filesOfPage(string $tag): array
    {
        return $this->filesOfPages[$tag] ?? [];
    }

    /**
     * Removes what an earlier export wrote and this one did not ask for, and records the rest.
     *
     * @param array<string, list<string>> $filesOfPages
     */
    public function finish(array $filesOfPages): int
    {
        $removed = 0;
        foreach (array_keys(array_diff_key($this->known, $this->wanted)) as $path) {
            $target = $this->target((string)$path);
            if ($this->files->isFile($target)) {
                if (!$this->files->remove($target)) {
                    throw new SiteExportException("$target should no longer be public, and could not be removed.");
                }
                $removed++;
            }
            for ($folder = dirname($target); $folder !== $this->root && $this->files->entriesIn($folder) === []; $folder = dirname($folder)) {
                $this->files->removeEmptyDirectory($folder);
            }
        }
        $paths = array_map('strval', array_keys($this->wanted));
        sort($paths);
        ksort($filesOfPages);
        $manifest = json_encode(['files' => $paths, 'pages' => (object)$filesOfPages], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        if (!$this->files->writeAtomically($this->root . '/' . self::MANIFEST, $manifest)) {
            throw new SiteExportException('The list of exported files could not be written.');
        }
        $this->files->remove($this->root . '/' . self::WRITING);

        return $removed;
    }

    public function written(): int
    {
        return $this->written;
    }

    public function count(): int
    {
        return count($this->wanted);
    }

    /** Notes a file before it is written, so that an interrupted export still knows it for its own. */
    private function remember(string $path): void
    {
        if (isset($this->known[$path])) {
            return;
        }
        $this->known[$path] = true;
        $this->files->append($this->root . '/' . self::WRITING, $path . "\n");
    }

    private function target(string $path): string
    {
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment[0] === '.' || preg_match('/[\x00-\x1f\\\\]/', $segment) === 1) {
                throw new SiteExportException("'$path' is not a path an export writes.");
            }
        }
        for ($folder = $path; ($folder = dirname($folder)) !== '.';) {
            if ($this->files->isLink($this->root . '/' . $folder)) {
                throw new SiteExportException("{$this->root}/$folder is a link: the export writes only inside its folder.");
            }
        }

        return $this->root . '/' . $path;
    }
}
