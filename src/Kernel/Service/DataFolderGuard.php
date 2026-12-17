<?php

namespace YesWiki\Kernel\Service;

/** Keeps Apache from running PHP out of the data folders and from serving uploads as pages, through blocks of rules in each one's .htaccess. */
final class DataFolderGuard
{
    public const FOLDERS = ['cache', 'custom', 'files'];

    public const BEGIN = '# BEGIN YesWiki: no PHP runs from this folder';

    public const UPLOADS_BEGIN = '# BEGIN YesWiki: uploaded files are never pages of the wiki';

    public const END = '# END YesWiki';

    private const RULES = <<<'HTACCESS'
        <FilesMatch "\.(php[0-9]?|phtml|pht|phar|phps)$">
            <IfModule mod_authz_core.c>
                Require all denied
            </IfModule>
            <IfModule !mod_authz_core.c>
                Order allow,deny
                Deny from all
            </IfModule>
        </FilesMatch>
        HTACCESS;

    private const UPLOADS_RULES = <<<'HTACCESS'
        <FilesMatch "(_|\.mm)$">
            ForceType application/octet-stream
        </FilesMatch>
        <FilesMatch "(?i)\.pdf_$">
            ForceType application/pdf
        </FilesMatch>
        <IfModule mod_mime.c>
            AddType image/avif .avif
            AddType image/webp .webp
            AddType video/webm .webm
        </IfModule>
        <IfModule mod_headers.c>
            Header set X-Content-Type-Options "nosniff"
            <FilesMatch "(?i)\.svg$">
                Header set Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox"
            </FilesMatch>
        </IfModule>
        HTACCESS;

    /** The block that keeps PHP from running, between its markers. */
    public static function block(): string
    {
        return self::BEGIN . "\n" . self::RULES . "\n" . self::END . "\n";
    }

    /** The block that keeps uploads from being pages, between its markers. */
    public static function uploadsBlock(): string
    {
        return self::UPLOADS_BEGIN . "\n" . self::UPLOADS_RULES . "\n" . self::END . "\n";
    }

    /** @return array<string, string> the blocks a data folder needs, by the marker each begins with */
    private static function blocksOf(string $folder): array
    {
        return [self::BEGIN => self::block()] + ($folder === 'files' ? [self::UPLOADS_BEGIN => self::uploadsBlock()] : []);
    }

    /** Writes the blocks into each data folder that has no .htaccess at all: two stats per folder, cheap enough for every request. */
    public static function provision(string $instanceDir): void
    {
        foreach (self::FOLDERS as $folder) {
            $directory = $instanceDir . '/' . $folder;
            if (is_dir($directory) && !is_file($directory . '/.htaccess')) {
                @file_put_contents($directory . '/.htaccess', implode("\n", self::blocksOf($folder)));
            }
        }
    }

    /**
     * Adds to each data folder's .htaccess the blocks it lacks, below what the file already says.
     *
     * @return list<string> the folders whose .htaccess was written
     */
    public static function guard(string $instanceDir): array
    {
        $written = [];
        foreach (self::FOLDERS as $folder) {
            $directory = $instanceDir . '/' . $folder;
            if (!is_dir($directory)) {
                continue;
            }
            $file = $directory . '/.htaccess';
            $existing = is_file($file) ? (string)file_get_contents($file) : '';
            $missing = array_filter(self::blocksOf($folder), static fn (string $begin): bool => !str_contains($existing, $begin), ARRAY_FILTER_USE_KEY);
            if ($missing === []) {
                continue;
            }
            $content = (trim($existing) === '' ? '' : rtrim($existing) . "\n\n") . implode("\n", $missing);
            if (file_put_contents($file, $content) !== false) {
                $written[] = $folder;
            }
        }

        return $written;
    }
}
