<?php

namespace YesWiki\Render\Service;

use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\TranslatableContent;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Federation\Service\ActivityPubService;
use YesWiki\Files\Service\AttachedFileAccess;
use YesWiki\Files\Service\LocalFiles;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\LanguageService;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Render\SiteExport\ExportedSite;
use YesWiki\Render\SiteExport\ExportFolder;
use YesWiki\Render\SiteExport\PageDescription;
use YesWiki\Render\SiteExport\PageRewriter;
use YesWiki\Render\SiteExport\SiteExportException;
use YesWiki\Render\SiteExport\SiteExportReport;
use YesWiki\Render\SiteExport\SiteFeeds;
use YesWiki\Render\SiteExport\SiteFiles;
use YesWiki\Render\SiteExport\WikiAddresses;
use YesWiki\Render\SiteExport\WrittenPage;
use YesWiki\Search\Service\TagsManager;

/** Writes what an anonymous visitor reads of the wiki as a site any web server can serve. */
class SiteExporter
{
    private const MISSING_PAGE = 'SiteExportPageThatDoesNotExist/nosuchhandler';

    /** What stands for the public address while a site is exported without one; nothing written keeps it. */
    private const NO_ADDRESS = 'http://exported-site.invalid';

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly DbService $dbService,
        private readonly AclService $aclService,
        private readonly AuthenticationService $authentication,
        private readonly RuntimeConfig $config,
        private readonly Storage $storage,
        private readonly LocalFiles $localFiles,
        private readonly AttachedFileAccess $attachedFileAccess,
        private readonly TranslatableContent $translatable,
        private readonly LanguageService $languageService,
        private readonly TagsManager $tagsManager,
        private readonly FormManager $formManager,
        private readonly TemplateEngine $twig,
    ) {
    }

    /** @param (callable(string, int, int): void)|null $progress told each page, its rank and how many there are */
    public function export(string $folder, string $publicUrl = '', ?callable $progress = null): SiteExportReport
    {
        if (!class_exists(\Dom\HTMLDocument::class)) {
            throw new SiteExportException('Exporting the site needs PHP 8.4 or later, this is ' . PHP_VERSION . '.');
        }

        return $this->authentication->runAs('', fn (): SiteExportReport => $this->exportAsNobody($folder, $publicUrl, $progress));
    }

    private function exportAsNobody(string $folder, string $publicUrl, ?callable $progress): SiteExportReport
    {
        $runtime = $this->container->get(YesWikiRuntime::class);
        $ownAddress = [(string)$this->config['base_url'], !empty($this->config['rewrite_mode'])];
        $baseUrl = ($publicUrl === '' ? self::NO_ADDRESS : $publicUrl) . '/?';

        return $runtime->servedAt($baseUrl, fn (): SiteExportReport => $this->write($runtime, $folder, $publicUrl, [[$baseUrl, false], $ownAddress], $progress));
    }

    /** @param list<array{0: string, 1: bool}> $bases the address the pages are rendered at, then the wiki's own */
    private function write(YesWikiRuntime $runtime, string $folder, string $publicUrl, array $bases, ?callable $progress): SiteExportReport
    {
        $report = new SiteExportReport();
        $existing = $this->existingContent();
        $public = array_filter($existing, fn (array $page): bool => $this->isPublic($page));
        $homeTag = $existing[mb_strtolower((string)$this->config['root_page'])]['tag'] ?? (string)$this->config['root_page'];
        $languages = $this->languages();
        $addresses = new WikiAddresses($bases, $homeTag, $publicUrl, $languages);
        $export = new ExportFolder($folder, $this->localFiles);
        $files = new SiteFiles($addresses, $export, $this->storage, $this->localFiles, $this->attachedFileAccess, $runtime->visit(...), $publicUrl !== '');

        if (!isset($public[mb_strtolower($homeTag)])) {
            $report->failures[$homeTag] = 'the home page is missing, or an anonymous visitor may not read it';
        }
        $public = $this->withoutPagesOnlyForTheWiki($runtime, $public, $addresses, $files, $report);

        $latest = $public;
        uasort($latest, static fn (array $one, array $other): int => [$other['time'], $one['tag']] <=> [$one['time'], $other['tag']]);
        $feeds = new SiteFeeds($addresses, $runtime->visit(...), array_column($latest, 'tag'), $this->formManager->getAllLabels(), (string)$this->config['yeswiki_name']);
        $tags = array_map(static fn (array $page): string => $page['tag'], $public);
        $contentsOfKeywords = $this->contentsOfKeywords($tags);
        $site = new ExportedSite($addresses, $tags, array_map('strval', array_keys($contentsOfKeywords)), $feeds, $report->onlyForTheWiki);
        $rewriter = new PageRewriter($addresses, $files, $site);

        $filesOfPages = [];
        $descriptions = [];
        $shown = [];
        $rank = 0;
        foreach ($public as $page) {
            $tag = $page['tag'];
            if ($progress !== null) {
                $progress($tag, ++$rank, count($public));
            }
            foreach ($languages as $language) {
                $written = $this->pageOf($tag, $language, $addresses);
                $files->startPage($written->file);
                try {
                    $response = $this->visit($runtime, $tag, $this->inLanguage($language, $languages));
                    $target = (string)$response->headers->get('Location');
                    if ($response->isRedirection() && $target !== '') {
                        $html = $this->redirectTo($site->addressOf($addresses->read($target) ?? ['query' => [], 'fragment' => ''], $language) ?? $target, $language);
                        $report->redirects += $language === $languages[0] ? 1 : 0;
                    } else {
                        ['html' => $html, 'title' => $title, 'summary' => $summary] = $rewriter->rewrite($this->htmlOf($response), $written);
                        $descriptions[$language][$tag] = new PageDescription($written->alternates[$language], $title, $summary, $page['time']);
                        $shown[$tag] = $page['time'];
                    }
                    $export->put($written->file, $html);
                } catch (SiteExportException $stopped) {
                    throw $stopped;
                } catch (\Throwable $thrown) {
                    $report->failures[$written->file === $addresses->pageFile($tag, $languages[0]) ? $tag : "$tag ($language)"] = $thrown->getMessage() !== '' ? $thrown->getMessage() : $thrown::class;
                    $this->keepLastVersion($export, $files, $written->file);
                }
                $filesOfPages[$written->file] = $files->usedByThePage();
            }
        }

        foreach ($languages as $language) {
            foreach ($contentsOfKeywords as $keyword => $contents) {
                $keyword = (string)$keyword;
                $written = new WrittenPage(
                    $site->keywordFile($keyword, $language),
                    $language,
                    array_combine($languages, array_map(static fn (string $each): string => $addresses->of($site->keywordFile($keyword, $each)), $languages)),
                    title: $keyword . ' - ' . $this->config['yeswiki_name']
                );
                $files->startPage($written->file);
                $html = $this->keywordPage($runtime, $keyword, array_intersect_key($descriptions[$language] ?? [], array_flip($contents)), $this->inLanguage($language, $languages));
                $export->put($written->file, $rewriter->rewrite($html, $written)['html']);
            }
            $this->writeMissingPage($runtime, $export, $files, $rewriter, $addresses, $language, $report);
            $feeds->general($language);
        }
        $report->keywords = count($contentsOfKeywords);

        $this->writeFragments($runtime, $export, $files, $rewriter, $site, $report);
        $this->takeFederatedFiles($files, $publicUrl);
        foreach ($feeds->documents($descriptions) as $file => $feed) {
            $export->put($file, $feed);
            $report->feeds++;
        }
        if ($publicUrl !== '') {
            $export->put('sitemap.xml', $this->sitemap($shown, $addresses));
        }

        $report->languages = $languages;
        $report->stillNamed = $rewriter->stillNamed();
        $report->leftOut = $files->leftOut();
        $report->pages = count($shown);
        $report->removed = $export->finish($filesOfPages);
        $report->written = $export->written();
        $report->files = $export->count();

        return $report;
    }

    /** Copies the images other servers fetch from this site for the forms published on the fediverse. */
    private function takeFederatedFiles(SiteFiles $files, string $publicUrl): void
    {
        if ($publicUrl === '' || $publicUrl !== $this->container->get(PublicSite::class)->url()) {
            return;
        }
        $activityPub = $this->container->get(ActivityPubService::class);
        foreach ($this->formManager->getAll() as $form) {
            if ($activityPub->hasActor($form)) {
                $files->startPage('actors/' . $form['id']);
                $entries = array_values($this->container->get(EntryManager::class)->search(['id' => $form['id']], true));
                array_map($files->take(...), $activityPub->filesOnPublicSite($form, $entries));
            }
        }
    }

    /**
     * The languages readers are offered, the wiki's own first; that one alone while `other_languages` turns on none, since nothing is translated then.
     *
     * @return non-empty-list<string>
     */
    private function languages(): array
    {
        $own = $this->translatable->wikiLanguage();
        $others = (array)$this->config->getValue('other_languages', []);

        return [$own, ...array_values(array_diff(array_intersect($this->languageService->installedLanguages(), $others), [$own]))];
    }

    /**
     * What asks the wiki for a language; nothing when there is only one, so that a page keeps the language it is written in.
     *
     * @param list<string> $languages
     *
     * @return array<string, string>
     */
    private function inLanguage(string $language, array $languages): array
    {
        return count($languages) > 1 ? ['lang' => $language] : [];
    }

    private function pageOf(string $tag, string $language, WikiAddresses $addresses): WrittenPage
    {
        $alternates = [];
        foreach ($addresses->languages() as $each) {
            $alternates[$each] = $addresses->of($addresses->pageFile($tag, $each));
        }

        return new WrittenPage($addresses->pageFile($tag, $language), $language, $alternates, $tag);
    }

    /**
     * The public pages, less those that only hold a form or lead to what is not exported.
     *
     * @param array<array-key, array{tag: string, type: string, time: string}> $public
     *
     * @return array<array-key, array{tag: string, type: string, time: string}>
     */
    private function withoutPagesOnlyForTheWiki(YesWikiRuntime $runtime, array $public, WikiAddresses $addresses, SiteFiles $files, SiteExportReport $report): array
    {
        $language = $addresses->languages()[0];
        $every = new ExportedSite($addresses, array_map(static fn (array $page): string => $page['tag'], $public), [], new SiteFeeds($addresses, $runtime->visit(...), [], [], ''));
        $rewriter = new PageRewriter($addresses, $files, $every);
        $leadsTo = [];
        foreach ($this->pagesWithActions() as $tag) {
            $known = mb_strtolower($tag);
            if (!isset($public[$known]) || $tag === $addresses->homeTag()) {
                continue;
            }
            try {
                $response = $this->visit($runtime, $tag, $this->inLanguage($language, $addresses->languages()));
            } catch (\Throwable) {
                continue;
            }
            $target = (string)$response->headers->get('Location');
            if ($response->isRedirection() && $target !== '') {
                $read = $addresses->read($target);
                if ($read !== null) {
                    $leadsTo[$known] = mb_strtolower(explode('/', $read['route'] ?? '')[0]);
                }
            } elseif ($rewriter->isOnlyForTheWiki((string)$response->getContent(), $this->pageOf($tag, $language, $addresses))) {
                $report->onlyForTheWiki[] = $tag;
                unset($public[$known]);
            }
        }
        do {
            $before = count($public);
            foreach ($leadsTo as $known => $target) {
                if (isset($public[$known]) && !isset($public[$target])) {
                    $report->onlyForTheWiki[] = $public[$known]['tag'];
                    unset($public[$known]);
                }
            }
        } while (count($public) !== $before);

        return $public;
    }

    /** @return list<string> */
    private function pagesWithActions(): array
    {
        $type = $this->dbService->quoteIdentifier('type');
        $body = $this->dbService->jsonAsText('body');
        $rows = $this->dbService->loadAll(
            "SELECT tag FROM {$this->dbService->prefixTable('pages')} WHERE latest = 'Y' AND parent = '' AND {$type} IN ('', ?) AND {$body} LIKE ? ORDER BY tag",
            [PageType::PAGE, '%{{%']
        );

        return array_map('strval', array_column($rows, 'tag'));
    }

    /**
     * @param array<array-key, string> $tags the exported ones, by lowercased tag
     *
     * @return array<array-key, list<string>> keyword, in one spelling whatever its case => the exported contents that carry it
     */
    private function contentsOfKeywords(array $tags): array
    {
        $contents = [];
        $spellings = [];
        foreach ($this->tagsManager->pairs() as ['keyword' => $keyword, 'tag' => $tag]) {
            if ($keyword !== '' && isset($tags[mb_strtolower($tag)])) {
                $contents[$spellings[mb_strtolower($keyword)] ??= $keyword][] = $tags[mb_strtolower($tag)];
            }
        }

        return array_map(static fn (array $carriers): array => array_values(array_unique($carriers)), $contents);
    }

    /**
     * @param array<array-key, PageDescription> $contents tag => what it says of itself
     * @param array<string, string>             $query
     */
    private function keywordPage(YesWikiRuntime $runtime, string $keyword, array $contents, array $query): string
    {
        uasort($contents, static fn (PageDescription $one, PageDescription $other): int => strnatcasecmp($one->title, $other->title));
        $pages = [];
        foreach ($contents as $tag => $content) {
            $pages[] = ['url' => '?' . rawurlencode((string)$tag), 'title' => $content->title, 'summary' => $content->summary];
        }

        return $this->stable('search' . $keyword, fn (): string => $runtime->visit('search', ['tags' => $keyword] + $query, fn (): string => $this->twig->renderPage(
            $this->twig->render('@core/site-keyword.twig', ['keyword' => $keyword, 'pages' => $pages])
        )));
    }

    private function writeMissingPage(YesWikiRuntime $runtime, ExportFolder $export, SiteFiles $files, PageRewriter $rewriter, WikiAddresses $addresses, string $language, SiteExportReport $report): void
    {
        $homes = $this->pageOf($addresses->homeTag(), $language, $addresses)->alternates;
        $written = new WrittenPage($addresses->languageFolder($language) . '404.html', $language, $homes, title: '404 - ' . $this->config['yeswiki_name']);
        $files->startPage($written->file);
        $missing = $this->visit($runtime, self::MISSING_PAGE, $this->inLanguage($language, $addresses->languages()));
        if ($missing->getStatusCode() !== Response::HTTP_NOT_FOUND) {
            $report->failures[$written->file] = 'the wiki answered ' . $missing->getStatusCode();

            return;
        }
        $html = $rewriter->rewrite(str_replace([self::MISSING_PAGE, rawurlencode(self::MISSING_PAGE)], $addresses->homeTag(), (string)$missing->getContent()), $written)['html'];
        $others = array_map(static fn (string $other): string => $addresses->of($other . '/'), array_slice($addresses->languages(), 1));
        if ($language === $addresses->languages()[0] && $others !== []) {
            $folders = json_encode($others, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
            $html = str_replace('<head>', <<<HTML
                <head><script>
                {$folders}.forEach(function (folder) {
                  if (window.location.pathname.indexOf(folder) !== 0) return;
                  document.addEventListener('DOMContentLoaded', function () {
                    fetch(folder + '404.html').then(function (answer) { return answer.text(); }).then(function (html) {
                      var page = new DOMParser().parseFromString(html, 'text/html');
                      document.title = page.title;
                      document.documentElement.lang = page.documentElement.lang;
                      document.body.innerHTML = page.body.innerHTML;
                      document.body.dispatchEvent(new CustomEvent('htmx:load', { bubbles: true }));
                    });
                  });
                });
                </script>
                HTML, $html);
        }
        $export->put($written->file, $html);
    }

    /** Writes the HTML of every entry a list, a map or a calendar opens, and of those these entries open in turn. */
    private function writeFragments(YesWikiRuntime $runtime, ExportFolder $export, SiteFiles $files, PageRewriter $rewriter, ExportedSite $site, SiteExportReport $report): void
    {
        $done = [];
        while (($waiting = array_diff_key($site->fragments(), $done)) !== []) {
            foreach ($waiting as $file => ['tag' => $tag, 'excluded' => $excluded, 'language' => $language]) {
                $done[$file] = true;
                $files->startPage($file);
                $query = array_filter(['excludeFields' => $excluded]) + $this->inLanguage($language, $site->addresses->languages());
                $response = $this->visit($runtime, "api/entries/html/$tag/fragment", $query);
                if ($response->getStatusCode() !== Response::HTTP_OK) {
                    $report->failures[$file] = 'the wiki answered ' . $response->getStatusCode();
                    $this->keepLastVersion($export, $files, $file);
                    continue;
                }
                $export->put($file, $rewriter->rewriteFragment((string)$response->getContent(), $this->pageOf($tag, $language, $site->addresses)));
            }
        }
    }

    /** @param array<string, string> $query */
    private function visit(YesWikiRuntime $runtime, string $route, array $query = []): Response
    {
        $response = null;
        $html = $this->stable($route, static function () use ($runtime, $route, $query, &$response): string {
            $response = $runtime->visit($route, $query);

            return (string)$response->getContent();
        });

        return ($response ?? new Response())->setContent($html);
    }

    /**
     * Renders so that what did not change gives the same bytes twice: one shuffle, and no identifiers made from the clock.
     *
     * @param callable(): string $render
     */
    private function stable(string $seed, callable $render): string
    {
        $start = time();
        mt_srand(crc32($seed));
        try {
            $html = $render();
        } finally {
            mt_srand();
        }
        $names = [];

        return (string)preg_replace_callback('~(?<![0-9a-f])[0-9a-f]{13}(?![0-9a-f])~', static function (array $found) use (&$names, $start): string {
            $made = (int)hexdec(substr($found[0], 0, 8));

            return $made < $start || $made > time() ? $found[0] : $names[$found[0]] ??= 'x' . (count($names) + 1);
        }, $html);
    }

    /** @return array<array-key, array{tag: string, type: string, time: string}> by lowercased tag */
    private function existingContent(): array
    {
        $type = $this->dbService->quoteIdentifier('type');
        $time = $this->dbService->quoteIdentifier('time');
        $rows = $this->dbService->loadAll(
            "SELECT tag, {$type} AS type, {$time} AS time FROM {$this->dbService->prefixTable('pages')}"
            . " WHERE latest = 'Y' AND parent = '' ORDER BY tag"
        );
        $content = [];
        foreach ($rows as $row) {
            $content[mb_strtolower((string)$row['tag'])] = ['tag' => (string)$row['tag'], 'type' => (string)$row['type'], 'time' => (string)$row['time']];
        }

        return $content;
    }

    /** @param array{tag: string, type: string, time: string} $page */
    private function isPublic(array $page): bool
    {
        return in_array($page['type'], ['', PageType::PAGE, PageType::ENTRY], true) && $this->aclService->hasAccess('read', $page['tag']);
    }

    private function htmlOf(Response $response): string
    {
        if ($response->getStatusCode() !== Response::HTTP_OK) {
            throw new \RuntimeException('the wiki answered ' . $response->getStatusCode());
        }
        $html = (string)$response->getContent();
        if (stripos($html, '<body') === false) {
            throw new \RuntimeException('the wiki did not answer with a page');
        }

        return $html;
    }

    private function redirectTo(string $address, string $language): string
    {
        $address = htmlspecialchars($address, ENT_QUOTES);
        $title = htmlspecialchars(_t('SITE_EXPORT_REDIRECT'), ENT_QUOTES);

        return <<<HTML
            <!doctype html>
            <html lang="{$language}">
            <head><meta charset="UTF-8"><title>{$title}</title><meta http-equiv="refresh" content="0; url={$address}"><link rel="canonical" href="{$address}"></head>
            <body><p>{$title} : <a href="{$address}">{$address}</a></p></body>
            </html>

            HTML;
    }

    /** Leaves a page that would not render as it was, with those of its files that are still public. */
    private function keepLastVersion(ExportFolder $export, SiteFiles $files, string $file): void
    {
        $files->startPage($file);
        if ($export->keep($file)) {
            foreach ($export->filesOfPage($file) as $address) {
                $files->take($address);
            }
        }
    }

    /** @param array<array-key, string> $shown tag => when the page last changed */
    private function sitemap(array $shown, WikiAddresses $addresses): string
    {
        $several = count($addresses->languages()) > 1;
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . ($several ? ' xmlns:xhtml="http://www.w3.org/1999/xhtml"' : '') . ">\n";
        foreach ($shown as $tag => $time) {
            $links = '';
            $own = [];
            foreach ($addresses->languages() as $language) {
                $own[$language] = htmlspecialchars($addresses->inFull($addresses->of($addresses->pageFile((string)$tag, $language))), ENT_XML1 | ENT_QUOTES);
                $links .= '<xhtml:link rel="alternate" hreflang="' . $language . '" href="' . $own[$language] . '"/>';
            }
            foreach ($own as $address) {
                $xml .= "  <url><loc>$address</loc><lastmod>" . substr($time, 0, 10) . '</lastmod>' . ($several ? $links : '') . "</url>\n";
            }
        }

        return $xml . "</urlset>\n";
    }
}
