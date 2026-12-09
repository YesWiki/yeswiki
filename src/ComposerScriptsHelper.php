<?php

namespace YesWiki\Core;

use Composer\Script\Event;

class ComposerScriptsHelper
{
    /**
     * SimplePie 1.9.0 indexes its normalisation table with a null scheme, which PHP 8.5 deprecates; fixed upstream in simplepie/simplepie#949 and #979.
     *
     * @var list<array{name: string, file: string, replacements: list<array{0: string, 1: string}>}>
     */
    private const VENDOR_BACKPORTS = [
        [
            'name' => 'SimplePie IRI null scheme on PHP 8.5',
            'file' => 'simplepie/simplepie/src/IRI.php',
            'replacements' => [
                [
                    'if ($return === null && isset($this->normalization[$this->scheme][$name])) {',
                    'if ($return === null && isset($this->scheme, $this->normalization[$this->scheme][$name])) {',
                ],
                [
                    "    protected function scheme_normalization()\n    {\n        if (isset(",
                    "    protected function scheme_normalization()\n    {\n        if (\$this->scheme === null) {\n            return;\n        }\n\n        if (isset(",
                ],
                [
                    '} elseif (!empty($this->normalization[$this->scheme][\'ipath\']) && $iauthority !== null && $iauthority !== \'\') {',
                    '} elseif ($this->scheme !== null && !empty($this->normalization[$this->scheme][\'ipath\']) && $iauthority !== null && $iauthority !== \'\') {',
                ],
            ],
        ],
    ];

    public static function postInstall(Event $event): void
    {
        echo "clean test files from svg-sanitize\n";
        array_map('unlink', glob('vendor/enshrined/svg-sanitize/tests/data/*.svg') ?: []);

        echo "clean example files from zebra_image\n";
        array_map('unlink', glob('vendor/stefangabos/zebra_image/examples/images/*') ?: []);
        if (is_dir('vendor/stefangabos/zebra_image/examples/images/')) {
            rmdir('vendor/stefangabos/zebra_image/examples/images/');
        }
        array_map('unlink', glob('vendor/stefangabos/zebra_image/examples/*') ?: []);
        if (is_dir('vendor/stefangabos/zebra_image/examples')) {
            rmdir('vendor/stefangabos/zebra_image/examples');
        }

        self::backportVendorFixes();
    }

    /** Applies upstream fixes a dependency has merged but not released yet; each is skipped once the installed code already carries it. */
    public static function backportVendorFixes(string $vendorDir = 'vendor'): void
    {
        foreach (self::VENDOR_BACKPORTS as $backport) {
            $path = $vendorDir . '/' . $backport['file'];
            $code = is_file($path) ? file_get_contents($path) : false;
            if ($code === false) {
                continue;
            }
            $patched = $code;
            foreach ($backport['replacements'] as [$search, $replace]) {
                if (str_contains($patched, $replace)) {
                    continue;
                }
                if (substr_count($patched, $search) !== 1) {
                    echo "!! {$backport['name']}: {$backport['file']} no longer matches, drop this backport\n";
                    continue 2;
                }
                $patched = str_replace($search, $replace, $patched);
            }
            if ($patched !== $code) {
                file_put_contents($path, $patched);
                echo "backported {$backport['name']}\n";
            }
        }
    }

    public static function postUpdate(Event $event): void
    {
        self::postInstall($event);

        $data = self::getPdfJsDistFiles();
        $fileData = self::extractPdfJsDistFileUrl($data);
        self::updatePdfJsDist($fileData);
    }

    /**
     * @return array<string, mixed> the decoded GitHub release payload, or [] if it could not be fetched
     */
    private static function getPdfJsDistFiles(): array
    {
        $url = 'https://api.github.com/repos/mozilla/pdf.js/releases/latest';
        try {
            $content = file_get_contents($url, false, stream_context_create([
                'http' => [
                    'user_agent' => 'Composer',
                    'timeout' => 5,
                ],
            ]));
        } catch (\Throwable $th) {
            return [];
        }
        if (!empty($content)) {
            $data = json_decode($content, true);
            if (is_array($data)) {
                return $data;
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $data the decoded GitHub release payload
     *
     * @return array<string, string> ['fileName' => ..., 'url' => ..., 'major_revision' => ..., 'minor_revision' => ..., 'buxfix_revision' => ...], or [] if no legacy dist asset is in the release
     */
    private static function extractPdfJsDistFileUrl(array $data): array
    {
        if (!empty($data['assets']) && is_array($data['assets'])) {
            foreach ($data['assets'] as $asset) {
                if (!empty($asset['name']) && is_string($asset['name'])
                    && !empty($asset['browser_download_url']) && is_string($asset['browser_download_url'])
                    && preg_match("/^pdfjs-(\d+)\.(\d+)\.(\d+)-legacy-dist\.zip$/i", $asset['name'], $match)) {
                    return [
                        'fileName' => $asset['name'],
                        'url' => $asset['browser_download_url'],
                        'major_revision' => $match[1],
                        'minor_revision' => $match[2],
                        'buxfix_revision' => $match[3],
                    ];
                }
            }
        }

        return [];
    }

    /**
     * @param array<string, string> $params as returned by extractPdfJsDistFileUrl()
     */
    private static function updatePdfJsDist(array $params): void
    {
        if (!empty($params['url'])) {
            if (is_dir('javascripts/vendor/')) {
                if (!is_dir('javascripts/vendor/pdfjs-dist/')
                    || self::pdfJsDistNeedsUpdate('javascripts/vendor/pdfjs-dist/revision.json', $params)) {
                    try {
                        $zipContent = file_get_contents($params['url'], false, stream_context_create([
                            'http' => [
                                'user_agent' => 'Composer',
                                'timeout' => 15,
                            ],
                        ]));
                        if (!empty($zipContent)) {
                            $temp = tmpfile();
                            if ($temp) {
                                $tmpFilename = stream_get_meta_data($temp)['uri'] ?? '';
                                if ($tmpFilename !== '' && file_put_contents($tmpFilename, $zipContent) !== false) {
                                    $zip = new \ZipArchive();
                                    if ($zip->open($tmpFilename)) {
                                        if (is_dir('javascripts/vendor/pdfjs-dist/')) {
                                            self::deleteFolder('javascripts/vendor/pdfjs-dist/');
                                        }
                                        if (!is_dir('javascripts/vendor/pdfjs-dist/')) {
                                            $zip->extractTo('javascripts/vendor/pdfjs-dist/');
                                            file_put_contents(
                                                'javascripts/vendor/pdfjs-dist/revision.json',
                                                json_encode([
                                                    'major_revision' => $params['major_revision'],
                                                    'minor_revision' => $params['minor_revision'],
                                                    'buxfix_revision' => $params['buxfix_revision'],
                                                ])
                                            );
                                            file_put_contents(
                                                'javascripts/vendor/pdfjs-dist/.htaccess',
                                                <<<TXT
                                                <IfModule mod_mime.c>
                                                  AddType text/javascript .mjs
                                                </IfModule>
                                                TXT
                                            );
                                            if (file_exists('src/assets/pdf-viewer.php')) {
                                                copy('src/assets/pdf-viewer.php', 'javascripts/vendor/pdfjs-dist/web/pdf-viewer.php');
                                            }
                                            echo "Pdfjs-dist updated ! \n";

                                            array_map('unlink', glob('javascripts/vendor/pdfjs-dist/web/*.pdf') ?: []);
                                            array_map('unlink', glob('javascripts/vendor/pdfjs-dist/web/*.js.map') ?: []);
                                            array_map('unlink', glob('javascripts/vendor/pdfjs-dist/build/*.js.map') ?: []);
                                        }
                                        $zip->close();
                                    } else {
                                        echo "!! Zip not downloaded : $zipContent\n";
                                    }
                                } else {
                                    echo "erro while putting zip into $tmpFilename\n";
                                }
                            } else {
                                echo "Not possible to create a tempfile !\n";
                            }
                        }
                    } catch (\Throwable $th) {
                        echo "error {$th->getMessage()}\n";
                        if (isset($zipContent)) {
                            echo "zipContent: $zipContent\n";
                        }
                    }
                    if (isset($temp) && $temp) {
                        fclose($temp);
                    }
                }
            }
        }
    }

    /**
     * @param array<string, string> $params as returned by extractPdfJsDistFileUrl()
     */
    private static function pdfJsDistNeedsUpdate(string $filePath, array $params): bool
    {
        if (!is_file($filePath)) {
            return true;
        }
        try {
            $jsonContent = file_get_contents($filePath);
            if (!empty($jsonContent)) {
                $versionsData = json_decode($jsonContent, true);
                if (is_array($versionsData)) {
                    if (empty($versionsData['major_revision'])
                        || $versionsData['major_revision'] < $params['major_revision']
                        || empty($versionsData['minor_revision'])
                        || $versionsData['minor_revision'] < $params['minor_revision']
                        || empty($versionsData['buxfix_revision'])
                        || $versionsData['buxfix_revision'] < $params['buxfix_revision']
                    ) {
                        return true;
                    }
                }
            }
        } catch (\Throwable $th) {
        }

        return false;
    }

    private static function deleteFolder(string $path): bool
    {
        $file2ignore = ['.', '..'];
        if (is_link($path)) {
            return unlink($path) !== false;
        }

        $continue = false;
        if ($res = opendir($path)) {
            $continue = true;
            while (($file = readdir($res)) !== false && $continue) {
                if (!in_array($file, $file2ignore)) {
                    $continue = self::delete($path . '/' . $file);
                }
            }
            closedir($res);
        }
        if ($continue) {
            return rmdir($path) !== false;
        }

        return false;
    }

    private static function delete(string $path): bool
    {
        if (empty($path)) {
            return false;
        }
        if (is_file($path)) {
            if (unlink($path)) {
                return true;
            }

            return false;
        }
        if (is_dir($path)) {
            return self::deleteFolder($path);
        }

        return false;
    }
}
