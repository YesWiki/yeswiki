<?php

namespace YesWiki\Render\SiteExport;

/** Reads the addresses a rendered page holds, and gives those of the exported site. */
final class WikiAddresses
{
    private const FILE_FOLDERS = ['src/assets/', 'styles/', 'javascripts/', 'themes/', 'extensions/', 'custom/', 'docs/', 'files/', 'cache/', 'private/'];

    /** @var list<array{root: string, rewrites: bool}> the address the export is rendered at first, then the wiki's own */
    private array $roots = [];

    private readonly string $siteFolder;

    /**
     * @param list<array{0: string, 1: bool}> $bases     the `base_url` and `rewrite_mode` of each address the wiki goes by
     * @param non-empty-list<string>          $languages the languages exported, the one at the root of the site first
     */
    public function __construct(
        array $bases,
        private readonly string $homeTag,
        private readonly string $publicUrl,
        private readonly array $languages,
    ) {
        foreach ($bases as [$base, $rewrites]) {
            $this->roots[] = ['root' => rtrim((string)preg_replace('~(index\.php)?(\?.*)?$~', '', $base), '/'), 'rewrites' => $rewrites];
        }
        $this->siteFolder = rtrim((string)parse_url($publicUrl, PHP_URL_PATH), '/');
    }

    /**
     * What an address points at: a `route` of the wiki or a `file` beside it; null when it leads elsewhere or inside the page.
     *
     * @return array{route?: string, file?: string, query: array<array-key, mixed>, fragment: string}|null
     */
    public function read(string $address): ?array
    {
        $address = trim($address);
        foreach ($this->roots as ['root' => $root, 'rewrites' => $rewrites]) {
            $rest = self::under($root, $address);
            if ($rest !== null) {
                return $this->readRest($rest, $rewrites);
            }
        }

        return null;
    }

    /** @return array{route?: string, file?: string, query: array<array-key, mixed>, fragment: string}|null */
    private function readRest(string $rest, bool $rewrites): ?array
    {
        [$rest, $fragment] = explode('#', $rest, 2) + [1 => ''];
        [$path, $queryString] = explode('?', $rest, 2) + [1 => ''];
        $path = rawurldecode(ltrim($path, '/'));
        $path = $path === 'index.php' ? '' : $path;

        foreach (self::FILE_FOLDERS as $folder) {
            if (str_starts_with($path, $folder) && !str_ends_with($path, '/')) {
                return ['file' => $path, 'query' => [], 'fragment' => $fragment];
            }
        }
        if ($path !== '' && !$rewrites) {
            return null;
        }

        $pieces = $queryString === '' ? [] : explode('&', $queryString);
        $route = $path;
        if ($route === '' && $pieces !== [] && !str_contains($pieces[0], '=')) {
            $route = rawurldecode((string)array_shift($pieces));
        }
        parse_str(implode('&', $pieces), $query);
        if ($route === '' && is_string($query['wiki'] ?? null)) {
            $route = $query['wiki'];
            unset($query['wiki']);
        }

        return ['route' => trim($route, '/') ?: $this->homeTag, 'query' => $query, 'fragment' => $fragment];
    }

    /** What follows a root in an address, null when it is not under it. */
    private static function under(string $root, string $address): ?string
    {
        if ($address === '' || $address[0] === '#') {
            return null;
        }
        $withoutScheme = (string)preg_replace('~^https?:~i', '', $address);
        $root = (string)preg_replace('~^https?:~i', '', $root);
        if (str_starts_with($withoutScheme, '//')) {
            if (strncasecmp($withoutScheme, $root, strlen($root)) !== 0) {
                return null;
            }
            $rest = substr($withoutScheme, strlen($root));

            return $rest === '' || str_contains('/?#', $rest[0]) ? $rest : null;
        }
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $address) === 1) {
            return null;
        }
        if ($address[0] !== '/') {
            return $address;
        }
        $folder = rtrim((string)parse_url('http:' . $root, PHP_URL_PATH), '/');

        return $folder === '' || str_starts_with($address, $folder . '/') ? substr($address, strlen($folder)) : null;
    }

    /** A pattern finding the wiki's addresses in any text, JSON included. */
    public function pattern(): string
    {
        $roots = array_map(
            static fn (array $root): string => str_replace('/', '\\\\?/', preg_quote((string)preg_replace('~^https?:~i', '', $root['root']), '~')),
            $this->roots
        );

        return '~(?:https?:)?(?:' . implode('|', $roots) . ')(?![\w.:-])(?:\\\\/|[^\s"\'<>`|\\\\])*~i';
    }

    /** A text without the address that stands for the public one while a site is exported without it. */
    public function withoutUnknownAddress(string $text): string
    {
        if ($this->publicUrl !== '') {
            return $text;
        }
        $host = preg_quote((string)preg_replace('~^https?://~i', '', $this->roots[0]['root']), '~');

        return (string)preg_replace('~(https?:(\\\\?/){2})?' . $host . '(?![\w.-])[^\s"\'<>`|\\\\]*~i', '', $text);
    }

    /**
     * The hosts of the wiki the exported site must not name.
     *
     * @return list<string>
     */
    public function wikiHosts(): array
    {
        $hosts = array_map(static fn (array $root): string => (string)parse_url($root['root'], PHP_URL_HOST), $this->roots);

        return array_values(array_diff(array_unique(array_filter($hosts)), [(string)parse_url($this->publicUrl, PHP_URL_HOST)]));
    }

    /** Whether an address is on a host of the wiki that the exported site must not name. */
    public function namesTheWiki(string $address): bool
    {
        return preg_match('~^(https?:)?//~i', $address) === 1 && in_array((string)parse_url($address, PHP_URL_HOST), $this->wikiHosts(), true);
    }

    /** Whether an address holds one of the wiki, as a bookmarklet or a link to share a page does. */
    public function isTheWikiIn(string $address): bool
    {
        $address = rawurldecode($address);
        foreach ($this->wikiHosts() as $host) {
            if (preg_match('~(?<![\w.-])' . preg_quote($host, '~') . '(?![\w-])~i', $address) === 1 && !str_starts_with($address, 'mailto:')) {
                return true;
            }
        }

        return false;
    }

    /** A summary an author did not write as such, without the addresses of the wiki their page may show. */
    public function withoutWikiAddresses(string $text): string
    {
        foreach ($this->wikiHosts() as $host) {
            $text = (string)preg_replace('~(?:https?://)?(?<![\w.-])' . preg_quote($host, '~') . '(?![\w-])\S*\s*~i', '', $text);
        }

        return $text;
    }

    /** @return non-empty-list<string> */
    public function languages(): array
    {
        return $this->languages;
    }

    /** Where a language starts in the export: '' or `en/`. */
    public function languageFolder(string $language): string
    {
        return $language === $this->languages[0] ? '' : $language . '/';
    }

    /** Where a page is written in the export. */
    public function pageFile(string $tag, string $language): string
    {
        if ($tag === $this->homeTag) {
            return $this->languageFolder($language) . 'index.html';
        }
        $folder = in_array(mb_strtolower($tag), $this->languages, true) ? $tag . '-page' : $tag;

        return $this->languageFolder($language) . $folder . '/index.html';
    }

    /** The exported address of a file of the export; that of a folder for its `index.html`. */
    public function of(string $path): string
    {
        $path = (string)preg_replace('~(^|/)index\.html$~', '$1', $path);

        return $this->siteFolder . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** An exported address in full, '' when the export was given no public address. */
    public function inFull(string $exported): string
    {
        if ($this->publicUrl === '') {
            return '';
        }

        return substr($this->publicUrl, 0, strlen(rtrim($this->publicUrl, '/')) - strlen($this->siteFolder)) . $exported;
    }

    public function homeTag(): string
    {
        return $this->homeTag;
    }

    public function siteFolder(): string
    {
        return $this->siteFolder;
    }
}
