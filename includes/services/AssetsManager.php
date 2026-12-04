<?php

namespace YesWiki\Core\Service;

use YesWiki\Wiki;

class AssetsManager
{
    protected const BACKWARD_PATH_MAPPING = [
        'tools/templates/libs/vendor/vue/vue.js' => 'javascripts/vendor/vue/vue.js',
        'tools/templates/libs/vendor/spectrum-colorpicker/spectrum.min.js' => 'javascripts/vendor/spectrum-colorpicker2/spectrum.min.js',
        'tools/templates/libs/vendor/spectrum-colorpicker/spectrum.min.css' => 'styles/vendor/spectrum-colorpicker2/spectrum.min.css',
        'tools/bazar/libs/vendor/leaflet/leaflet.js' => 'javascripts/vendor/leaflet/leaflet.min.js',
        'tools/bazar/libs/vendor/leaflet/leaflet-providers.js' => 'javascripts/vendor/leaflet-providers/leaflet-providers.js',
        'tools/bazar/libs/vendor/leaflet/leaflet.css' => 'styles/vendor/leaflet/leaflet.css',
        'tools/bazar/libs/vendor/leaflet/markercluster/MarkerCluster.css' => 'styles/vendor/leaflet-markercluster/leaflet.markercluster.css',
        'tools/bazar/libs/vendor/leaflet/markercluster/leaflet.markercluster.js' => 'javascripts/vendor/leaflet-markercluster/leaflet-markercluster.min.js',
        'tools/bazar/libs/vendor/leaflet/fullscreen/Control.FullScreen.css' => 'styles/vendor/leaflet-fullscreen/leaflet-fullscreen.css',
        'tools/bazar/libs/vendor/leaflet/fullscreen/Control.FullScreen.js' => 'javascripts/vendor/leaflet-fullscreen/leaflet-fullscreen.js',
        'tools/bazar/presentation/javascripts/form-builder.min.js' => 'javascripts/vendor/formBuilder/form-builder.min.js',
        'tools/bazar/libs/vendor/jquery-ui-sortable/jquery-ui.min.js' => 'javascripts/vendor/jquery-ui-sortable/jquery-ui.min.js',
        'tools/templates/libs/vendor/datatables/jquery.dataTables.min.js' => 'javascripts/vendor/datatables-full/jquery.dataTables.min.js',
        'tools/templates/libs/vendor/datatables/dataTables.bootstrap.min.css' => 'styles/vendor/datatables-full/dataTables.bootstrap.min.css',
        'tools/bazar/libs/vendor/fullcalendar/fullcalendar.min.css' => 'styles/vendor/fullcalendar-jquery-v3.10.0/fullcalendar.min.css',
        'tools/bazar/libs/vendor/fullcalendar/fullcalendar.min.js' => 'javascripts/vendor/fullcalendar-jquery-v3.10.0/fullcalendar.min.js',
        'tools/bazar/libs/vendor/fullcalendar/locale-all.js' => 'javascripts/vendor/fullcalendar-jquery-v3.10.0/locale-all.min.js',
        'tools/bazar/libs/vendor/moment.min.js' => 'javascripts/vendor/moment/moment-with-locales.min.js',
        'tools/templates/libs/vendor/iframeResizer.contentWindow.min.js' => 'javascripts/vendor/iframe-resizer/iframeResizer.contentWindow.min.js',
        'tools/templates/libs/vendor/iframeResizer.min.js' => 'javascripts/vendor/iframe-resizer/iframeResizer.min.js',
    ];

    protected const PRODUCTION_PATH_MAPPING = [
        'javascripts/vendor/vue/vue.js' => 'javascripts/vendor/vue/vue.min.js',
    ];

    protected const MODULE_GRAPH_CACHE = 'cache/es-module-graph.json';
    protected const STYLE_BUNDLES = 'cache/styles';
    protected const CSS_IMPORT_PATTERN = '/@import\s+(?:url\(\s*)?([\'"]?)([^\'")\s;]+)\1\s*\)?\s*([^;]*);/i';
    protected const IMPORT_PATTERN = '/(?:^|[;\s])(?:import\s+(?:[\w*{}\s,$]+\s+from\s+)?|export\s+[\w*{}\s,$]+\s+from\s+|import\s*\(\s*|import\.meta\.resolve\(\s*)[\'"]([^\'"]+)[\'"]/m';

    protected $wiki;
    protected array $moduleEntries = [];
    protected array $inlineModules = [];
    private ?array $moduleGraph = null;
    private bool $moduleGraphChanged = false;

    public function __construct(Wiki $wiki)
    {
        $this->wiki = $wiki;
    }

    public function AddCSS($style)
    {
        if (!isset($GLOBALS['css'])) {
            $GLOBALS['css'] = '';
        }
        if (!empty($style) && !strpos($GLOBALS['css'], '<style>' . "\n" . $style . '</style>')) {
            $GLOBALS['css'] .= '  <style>' . "\n" . $style . '</style>' . "\n";
        }
    }

    public function AddCSSFile($file, $conditionstart = '', $conditionend = '', $attrs = '')
    {
        if (!isset($GLOBALS['css'])) {
            $GLOBALS['css'] = '';
        }

        $code = $this->LinkCSSFile($file, $conditionstart, $conditionend, $attrs);

        if ($code && !strpos($GLOBALS['css'], $code)) {
            $GLOBALS['css'] .= $code;
        }
    }

    /** The link tag of a style sheet, a local file being versioned by its modification time so browsers fetch it again once it changed. */
    public function LinkCSSFile($file, $conditionstart = '', $conditionend = '', $attrs = '')
    {
        $file = $this->mapFilePath($file);
        $isUrl = strpos($file, 'http://') === 0 || strpos($file, 'https://') === 0;

        if ($isUrl || !empty($file) && file_exists($file)) {
            $href = $isUrl
                ? $file . (str_contains($file, '?') ? '&' : '?') . 'v=' . $this->wiki->GetConfigValue('yeswiki_release', null)
                : $this->versionedUrl($file);

            return <<<HTML
                $conditionstart
                <link rel="stylesheet" href="{$href}" $attrs>
                $conditionend
            HTML;
        }

        return '';
    }

    public function AddJavascript($script, $module = false)
    {
        if (!isset($GLOBALS['js'])) {
            $GLOBALS['js'] = '';
        }
        if (!empty($script) && !strpos($GLOBALS['js'], $script . '</script>')) {
            $GLOBALS['js'] .= '  <script' . ($module ? ' type="module"' : '') . '>' . "\n" . $script . '</script>' . "\n";
            if ($module) {
                $this->inlineModules[] = $script;
            }
        }
    }

    public function AddJavascriptFile($file, $first = false, $module = false)
    {
        if (!isset($GLOBALS['js'])) {
            $GLOBALS['js'] = '';
        }

        $revision = $this->wiki->GetConfigValue('yeswiki_release', null);
        $initChar = (strpos($file, '?') !== false) ? '&' : '?';
        $rev = ($revision) ? $initChar . 'v=' . $revision : '';

        $file = $this->mapFilePath($file);

        if (!empty($file) && file_exists($file)) {
            if ($module) {
                $this->moduleEntries[] = $file;
            }
            $code = "<script src='{$this->versionedUrl($file)}'";
            if (!str_contains($GLOBALS['js'], $code) || $first) {
                if (!$first) {
                    $code .= ' defer';
                }
                if ($module) {
                    $code .= " type='module'";
                }
                $code .= '></script>' . "\n";
                if ($first) {
                    $GLOBALS['js'] = $code . $GLOBALS['js'];
                } else {
                    $GLOBALS['js'] .= $code;
                }
            }
        } elseif (strpos($file, 'http://') === 0 || strpos($file, 'https://') === 0) {
            $code = "<script defer src='$file$rev'></script>";
            if (!str_contains($GLOBALS['js'], $code)) {
                $GLOBALS['js'] .= $code . "\n";
            }
        }
    }

    /** The import map giving each module the page's modules import the same versioned URL as a script tag, so no module runs against a stale import. */
    public function importMap(): string
    {
        $pending = $this->moduleEntries;
        $imported = [];
        foreach ($this->inlineModules as $script) {
            foreach ($this->importsOf($script, '.') as $dependency) {
                $imported[$dependency] = true;
                $pending[] = $dependency;
            }
        }
        while (($file = array_pop($pending)) !== null) {
            foreach ($this->importsOfFile($file) as $dependency) {
                if (!isset($imported[$dependency])) {
                    $imported[$dependency] = true;
                    $pending[] = $dependency;
                }
            }
        }
        if ($this->moduleGraphChanged) {
            $this->moduleGraph = array_filter($this->moduleGraph, 'is_file', ARRAY_FILTER_USE_KEY);
            @file_put_contents(self::MODULE_GRAPH_CACHE, json_encode(['pattern' => self::IMPORT_PATTERN, 'modules' => $this->moduleGraph]));
            $this->moduleGraphChanged = false;
        }
        if (empty($imported)) {
            return '';
        }
        $imports = [];
        foreach (array_keys($imported) as $file) {
            if (is_file($file)) {
                $imports["{$this->wiki->getBaseUrl()}/$file"] = $this->versionedUrl($file);
            }
        }
        ksort($imports);

        return '<script type="importmap">' . json_encode(['imports' => $imports], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "</script>\n";
    }

    /** The link tag of a local style sheet with its local @import rules inlined into one file of cache/styles, so its parts come in one request and are never stale. */
    public function LinkBundledCSSFile(string $file, string $attrs = ''): string
    {
        $file = $this->mapFilePath($file);
        $bundle = is_file($file) ? $this->styleBundle($file) : null;
        if ($bundle === null) {
            return $this->LinkCSSFile($file, '', '', $attrs);
        }

        return "<link rel=\"stylesheet\" href=\"{$this->versionedUrl($bundle)}\" $attrs>\n";
    }

    /** The path of the bundle of a style sheet, built again when the sheet or one of the files it imports changed, or null when it cannot be written. */
    protected function styleBundle(string $file): ?string
    {
        $bundle = self::STYLE_BUNDLES . '/' . preg_replace('/[^\w.-]+/', '_', $file);
        $manifest = json_decode((string)@file_get_contents("$bundle.json"), true);
        if (is_array($manifest) && is_file($bundle) && $manifest === $this->mtimes(array_keys($manifest))) {
            return $bundle;
        }
        $parts = [];
        $remote = [];
        $css = $this->inlineImports($file, $parts, $remote);
        if (!is_dir(self::STYLE_BUNDLES) && !@mkdir(self::STYLE_BUNDLES, 0755, true)) {
            return null;
        }
        $temporary = "$bundle." . getmypid() . '.tmp';
        if (@file_put_contents($temporary, implode("\n", $remote) . "\n" . $css) === false || !@rename($temporary, $bundle)) {
            @unlink($temporary);

            return null;
        }
        @file_put_contents("$bundle.json", json_encode($this->mtimes(array_keys($parts))));

        return $bundle;
    }

    /** [file => modification time] of some files. */
    protected function mtimes(array $files): array
    {
        return array_combine($files, array_map(fn ($f) => @filemtime($f), $files));
    }

    /** The content of a style sheet with its local imports inlined once each and its url() made relative to cache/styles; remote imports go to $remote. */
    protected function inlineImports(string $file, array &$parts, array &$remote): string
    {
        if (isset($parts[$file]) || !is_file($file)) {
            return '';
        }
        $parts[$file] = true;
        $css = preg_replace(['/^\xEF\xBB\xBF/', '/@charset\s+[^;]+;/i'], '', (string)file_get_contents($file));
        $imports = [];
        $css = preg_replace_callback(self::CSS_IMPORT_PATTERN, function ($m) use (&$imports) {
            $imports[] = $m;

            return "\0import" . (count($imports) - 1) . "\0";
        }, $css);
        $css = preg_replace_callback('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', fn ($m) => 'url(' . $m[1] . $this->rebasedUrl($m[2], dirname($file)) . $m[1] . ')', $css);

        return preg_replace_callback('/\0import(\d+)\0/', function ($found) use ($imports, $file, &$parts, &$remote) {
            $m = $imports[(int)$found[1]];
            if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|/)#i', $m[2])) {
                $remote[] = $m[0];

                return '';
            }
            $content = $this->inlineImports($this->normalizedPath(dirname($file) . '/' . strtok($m[2], '?#')), $parts, $remote);

            return trim($m[3]) === '' ? $content : '@media ' . trim($m[3]) . " {\n$content\n}";
        }, $css);
    }

    /** A url() of a style sheet of a folder, rewritten to work from cache/styles; absolute, data and anchor urls are kept. */
    protected function rebasedUrl(string $url, string $directory): string
    {
        if (preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|/|\#)#i', $url)) {
            return $url;
        }

        return '../../' . $this->normalizedPath("$directory/$url");
    }

    /** A relative path with its . and .. segments resolved. */
    protected function normalizedPath(string $path): string
    {
        $out = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..' && $out && end($out) !== '..') {
                array_pop($out);
            } elseif ($segment !== '.' && $segment !== '') {
                $out[] = $segment;
            }
        }

        return implode('/', $out);
    }

    /** The URL of a local file, versioned by its modification time so it changes exactly when the file does. */
    public function versionedUrl(string $file): string
    {
        return "{$this->wiki->getBaseUrl()}/$file" . (str_contains($file, '?') ? '&' : '?') . 'v=' . @filemtime(strtok($file, '?'));
    }

    /** The local files a local module imports, read again only when the module changed since it was cached. */
    protected function importsOfFile(string $file): array
    {
        if ($this->moduleGraph === null) {
            $cached = is_file(self::MODULE_GRAPH_CACHE) ? json_decode((string)file_get_contents(self::MODULE_GRAPH_CACHE), true) : null;
            $this->moduleGraph = ($cached['pattern'] ?? null) === self::IMPORT_PATTERN ? $cached['modules'] : [];
        }
        $mtime = @filemtime($file);
        if ($mtime === false) {
            return [];
        }
        if (($this->moduleGraph[$file]['mtime'] ?? null) !== $mtime) {
            $this->moduleGraph[$file] = ['mtime' => $mtime, 'imports' => $this->importsOf((string)file_get_contents($file), dirname($file))];
            $this->moduleGraphChanged = true;
        }

        return $this->moduleGraph[$file]['imports'];
    }

    /** The local files a module's source imports or resolves, with literal specifiers, relative to the wiki root. */
    protected function importsOf(string $source, string $directory): array
    {
        preg_match_all(self::IMPORT_PATTERN, $source, $matches);
        $basePath = rtrim((string)parse_url($this->wiki->getBaseUrl(), PHP_URL_PATH), '/');
        $imports = [];
        foreach ($matches[1] as $specifier) {
            if (str_starts_with($specifier, './') || str_starts_with($specifier, '../')) {
                $path = $directory . '/' . $specifier;
            } elseif (str_starts_with($specifier, '/') && !str_starts_with($specifier, '//')) {
                $path = substr($specifier, strlen($basePath));
            } else {
                continue;
            }
            $resolved = [];
            foreach (explode('/', strtok($path, '?#')) as $segment) {
                if ($segment === '..') {
                    array_pop($resolved);
                } elseif ($segment !== '.' && $segment !== '') {
                    $resolved[] = $segment;
                }
            }
            $imports[] = implode('/', $resolved);
        }

        return array_values(array_unique($imports));
    }

    private function mapFilePath($file)
    {
        if (array_key_exists($file, self::BACKWARD_PATH_MAPPING)) {
            $file = self::BACKWARD_PATH_MAPPING[$file];
        }

        if ($this->wiki->GetConfigValue('debug') != 'yes') {
            if (array_key_exists($file, self::PRODUCTION_PATH_MAPPING)) {
                $file = self::PRODUCTION_PATH_MAPPING[$file];
            }
        }

        return $file;
    }
}
