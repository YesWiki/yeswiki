<?php

namespace YesWiki\Attach\Service;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/** Writes the Apache rules that keep an uploaded file from being run as a page of the wiki. */
class UploadFolderProtection
{
    public const RULES = <<<'HTACCESS'
        # Uploaded files are never pages of the wiki.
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

    public function __construct(private ParameterBagInterface $params)
    {
    }

    /** Adds the rules to the .htaccess of the upload folder, after those a webmaster may have written there. */
    public function install(): void
    {
        $folder = rtrim($this->params->get('attach_config')['upload_path'], '/');
        if (!is_dir($folder) && !@mkdir($folder, 0755, true)) {
            throw new \Exception("Cannot create the folder {$folder}");
        }
        $file = $folder . '/.htaccess';
        $existing = is_file($file) ? (string)file_get_contents($file) : '';
        if (str_contains($existing, self::RULES)) {
            return;
        }
        $content = $existing === '' ? self::RULES : rtrim($existing) . "\n\n" . self::RULES;
        if (@file_put_contents($file, $content) !== strlen($content)) {
            throw new \Exception("Cannot write {$file}");
        }
    }
}
