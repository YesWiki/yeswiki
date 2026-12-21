<?php

include_once 'tools/tags/libs/tags.functions.php';
include_once 'tools/tags/libs/vendor/PHPePub/EPub.php';

/** An ebook that only embeds images from public addresses or from the folders the wiki serves. */
class WikiEbook extends EPub
{
    private const IMAGE_FOLDERS = ['files', 'cache', 'custom', 'themes', 'tools', 'styles'];

    private string $baseUrl;

    public function __construct(string $baseUrl)
    {
        parent::__construct();
        $this->baseUrl = preg_replace('`(wakka\.php|index\.php)?\?.*$`', '', $baseUrl);
    }

    /** Returns the image data PHPePub expects, or false when the source may not be read. */
    public function getImage($source)
    {
        $content = $this->readImage((string)$source);
        if ($content === null) {
            return false;
        }
        $copy = tempnam(sys_get_temp_dir(), 'ebook');
        try {
            file_put_contents($copy, $content);

            return parent::getImage($copy);
        } finally {
            unlink($copy);
        }
    }

    /** Leaves link tags alone: the book carries its own style sheet, and following them would read any file or address. */
    protected function processChapterLinks(&$xmlDoc, $externalReferences = EPub::EXTERNAL_REF_ADD, $baseDir = '', $htmlDir = '', $backPath = '')
    {
        return true;
    }

    private function readImage(string $source): ?string
    {
        $documentRoot = ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/';
        if (str_starts_with($source, $documentRoot)) {
            $source = substr($source, strlen($documentRoot));
        }
        $isUrl = preg_match('`^[a-z][a-z0-9+.-]*:`i', $source) === 1;
        if (!$isUrl || str_starts_with($source, $this->baseUrl)) {
            $content = $this->readServedImage($source);
            if ($content !== null || !$isUrl) {
                return $content;
            }
        }

        return preg_match('`^https?://`i', $source) ? (read_ebook_cover_image($source)['content'] ?? null) : null;
    }

    private function readServedImage(string $source): ?string
    {
        $basePath = parse_url($this->baseUrl, PHP_URL_PATH) ?: '/';
        $path = str_starts_with($source, $this->baseUrl)
            ? substr($source, strlen($this->baseUrl))
            : preg_replace('`^' . preg_quote($basePath, '`') . '`', '', preg_replace('`^/+`', '/', $source));
        $file = realpath(rawurldecode(preg_replace('`[?#].*$`', '', ltrim($path, '/'))));
        if ($file === false || !is_file($file)) {
            return null;
        }
        foreach (self::IMAGE_FOLDERS as $folder) {
            $root = realpath($folder);
            if ($root !== false && str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
                return @getimagesize($file) === false ? null : file_get_contents($file);
            }
        }

        return null;
    }
}
