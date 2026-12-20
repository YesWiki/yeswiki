<?php

namespace YesWiki\Render\SiteExport;

use YesWiki\Kernel\Routing\ReservedTags;

/** What the exported site holds, and the address each thing has there. */
final class ExportedSite
{
    /** Query parameters that only say where the visitor came from. */
    private const TRAVEL_PARAMETERS = ['redirected_from', 'incomingurl'];

    /** Query parameters entry-list-browser.js answers on the exported page. */
    private const LIST_PARAMETERS = ['facet', 'keywords', 'sort', 'selectedID', 'pageID'];

    /** @var array<array-key, string> keyword => its folder */
    private array $keywordFolders = [];

    /** @var array<string, string> lowercased keyword => keyword */
    private array $keywordSpellings = [];

    /** @var array<string, array{tag: string, excluded: string, language: string}> file => the entry it shows */
    private array $fragments = [];

    /**
     * @param array<array-key, string> $pages          lowercased tag => tag
     * @param list<string>             $keywords
     * @param list<string>             $onlyForTheWiki public pages left out because only the wiki can answer them
     */
    public function __construct(
        public readonly WikiAddresses $addresses,
        private readonly array $pages,
        array $keywords,
        private readonly SiteFeeds $feeds,
        private readonly array $onlyForTheWiki = [],
    ) {
        sort($keywords, SORT_STRING);
        $taken = [];
        foreach ($keywords as $keyword) {
            $slug = mb_strtolower(\URLify::slug($keyword));
            $mark = substr(hash('sha256', $keyword), 0, 8);
            $slug = $slug === '' ? $mark : $slug;
            $slug = isset($taken[$slug]) ? "$slug-$mark" : $slug;
            $taken[$slug] = true;
            $this->keywordFolders[$keyword] = $slug;
            $this->keywordSpellings[mb_strtolower($keyword)] ??= $keyword;
        }
    }

    /** The exported spelling of a tag, null when the page is not in the export. */
    public function page(string $tag): ?string
    {
        return $this->pages[mb_strtolower($tag)] ?? null;
    }

    /** Whether a route asks the wiki to do something, rather than to show a page. */
    public function asksTheWiki(string $route): bool
    {
        $tag = explode('=', explode('/', $route)[0])[0];

        return ReservedTags::isReserved($tag) || $this->page($tag) !== null || in_array(mb_strtolower($tag), array_map(mb_strtolower(...), $this->onlyForTheWiki), true);
    }

    /** @return list<string> */
    public function keywords(): array
    {
        return array_map('strval', array_keys($this->keywordFolders));
    }

    public function keywordFile(string $keyword, string $language): string
    {
        return $this->addresses->languageFolder($language) . 'keywords/' . $this->keywordFolders[$keyword] . '/index.html';
    }

    /** The exported address of a keyword's page, null when no exported content carries it. */
    public function keywordAddress(string $keyword, string $language): ?string
    {
        $keyword = trim($keyword);
        $known = isset($this->keywordFolders[$keyword]) ? $keyword : $this->keywordSpellings[mb_strtolower($keyword)] ?? null;

        return $known === null ? null : $this->addresses->of($this->keywordFile($known, $language));
    }

    /** The exported address of an entry's HTML alone, as lists, maps and calendars open it. */
    public function fragmentAddress(string $tag, string $excluded, string $language): ?string
    {
        $tag = $this->page($tag);
        if ($tag === null) {
            return null;
        }
        $file = $this->addresses->languageFolder($language) . $this->fragmentFolder($excluded) . $tag . '.html';
        $this->fragments[$file] ??= ['tag' => $tag, 'excluded' => $excluded, 'language' => $language];

        return $this->addresses->of($file);
    }

    /** The address of every fragment at once, with `__TAG__` where the tag goes. */
    public function fragmentTemplate(string $excluded, string $language): string
    {
        return $this->addresses->of($this->addresses->languageFolder($language) . $this->fragmentFolder($excluded)) . '__TAG__.html';
    }

    private function fragmentFolder(string $excluded): string
    {
        return 'fragments/' . ($excluded === '' ? '' : substr(hash('sha256', $excluded), 0, 8) . '/');
    }

    /** @return array<string, array{tag: string, excluded: string, language: string}> every fragment asked for so far */
    public function fragments(): array
    {
        return $this->fragments;
    }

    /**
     * Where a route of the wiki is found in the export, null when it has no place there.
     *
     * @param array{route?: string, file?: string, query: array<array-key, mixed>, fragment: string} $read
     */
    public function addressOf(array $read, string $language): ?string
    {
        $route = $read['route'] ?? '';
        $query = $read['query'];
        $asked = $query['lang'] ?? null;
        if (is_string($asked) && in_array($asked, $this->addresses->languages(), true)) {
            $language = $asked;
        }
        unset($query['lang']);

        if (preg_match('~^api/entries/html/([^/]+)/fragment$~i', $route, $found) === 1) {
            return $this->fragmentAddress($found[1], self::text($query, 'excludeFields'), $language);
        }
        $feed = $this->feeds->address($route, $query, $language, $this);
        if ($feed !== null) {
            return $feed;
        }
        if (ReservedTags::canonical($route) === 'search') {
            return self::text($query, 'tags') === '' ? null : $this->keywordAddress(self::text($query, 'tags'), $language);
        }

        [$tag, $method] = explode('/', $route, 2) + [1 => ''];
        $tag = $this->page(explode('=', $tag)[0]);
        $query = array_diff_key($query, array_flip(self::TRAVEL_PARAMETERS));
        if ($tag === null || !in_array($method, ['', 'show', 'iframe'], true) || array_diff(array_keys($query), self::LIST_PARAMETERS) !== []) {
            return null;
        }

        return $this->addresses->of($this->addresses->pageFile($tag, $language)) . ($query === [] ? '' : '?' . http_build_query($query)) . ($read['fragment'] === '' ? '' : '#' . $read['fragment']);
    }

    /** @param array<array-key, mixed> $query */
    private static function text(array $query, string $name): string
    {
        return is_string($query[$name] ?? null) ? trim($query[$name]) : '';
    }
}
