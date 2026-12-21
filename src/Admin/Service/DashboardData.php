<?php

namespace YesWiki\Admin\Service;

use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\PageSummary;
use YesWiki\Identity\Entity\Avatar;
use YesWiki\Identity\Entity\User;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AvatarService;
use YesWiki\Identity\Service\ShareCredits;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Search\Service\TagsManager;
use YesWiki\Social\Service\CommentService;

/** What the dashboard shows. */
class DashboardData
{
    /** Pages listed in the A-Z index before it says how many it left out. */
    private const INDEX_CAP = 500;

    /** Rows read per row shown, so a list still fills after the unreadable ones are dropped. */
    private const ACL_OVERFETCH = 4;

    /** A wiki sits at the root or a directory or two down; a deeper path in front of a query is an article url carrying tracking parameters, not a site. */
    private const ORIGIN_PATH_MAX_DEPTH = 2;

    public function __construct(
        private readonly DbService $dbService,
        private readonly PageManager $pageManager,
        private readonly UserManager $userManager,
        private readonly CommentService $commentService,
        private readonly AvatarService $avatarService,
        private readonly AclService $aclService,
        private readonly TagsManager $tagsManager,
        private readonly UrlFormatter $urlFormatter,
        private readonly ShareCredits $credits,
        private readonly PageSummary $summary,
    ) {
    }

    /** @return array{pages: int, entries: int, accounts: int, files: int} what the reader may read of each */
    public function figures(): array
    {
        $readable = $this->aclService->readableFilter();
        $totals = array_column($this->dbService->loadAll(
            'SELECT type, COUNT(*) AS total FROM' . $this->dbService->prefixTable('pages')
            . "WHERE latest = 'Y' AND parent = ''"
            . ($readable->isEmpty() ? '' : ' AND ' . $readable->sql)
            . ' GROUP BY type',
            $readable->params
        ), 'total', 'type');

        return array_map(
            static fn (string $type): int => (int)($totals[$type] ?? 0),
            ['pages' => PageType::PAGE, 'entries' => PageType::ENTRY, 'accounts' => PageType::USER, 'files' => PageType::FILE]
        );
    }

    /** Whether the current person may create a page: a reserved tag never has rights of its own, so it answers with the wiki's default ones. */
    public function mayCreatePage(): bool
    {
        return $this->aclService->hasAccess('write', 'dashboard');
    }

    /**
     * What changed last, without the accounts, which have a list of their own.
     *
     * @return list<array{tag: string, title: string, time: string, user: string, credit: string|null, avatar: Avatar, url: string, history: string}>
     */
    public function recentPages(int $max): array
    {
        $pages = $this->readableOnly(
            array_filter($this->pageManager->getRecentlyChanged($max * self::ACL_OVERFETCH) ?? [], static fn (array $page): bool => $page['type'] !== PageType::USER),
            'tag',
            $max
        );

        return array_map(fn (array $page): array => [
            'tag' => (string)$page['tag'],
            'title' => $this->titleOf((string)$page['tag']),
            'time' => (string)$page['time'],
            'user' => (string)$page['user'],
            'credit' => $this->credits->creditOf((string)$page['tag'], (int)$page['id'], (string)$page['user']),
            'avatar' => $this->avatarService->forName((string)$page['user']),
            'url' => $this->urlFormatter->href('', (string)$page['tag'], null, false),
            'history' => $this->urlFormatter->href('revisions', (string)$page['tag'], null, false),
        ], $pages);
    }

    /**
     * The newest accounts.
     *
     * @return list<array{name: string, signuptime: string, avatar: Avatar, url: string}>
     */
    public function newestAccounts(int $max): array
    {
        $users = $this->userManager->getAll(['name', 'signuptime']);
        usort($users, fn (User $a, User $b) => strcmp((string)$b['signuptime'], (string)$a['signuptime']));

        return array_map(fn (User $user): array => [
            'name' => $user->getName(),
            'signuptime' => (string)$user['signuptime'],
            'avatar' => $this->avatarService->forName($user->getName()),
            'url' => $this->urlFormatter->href('', $user->getName(), null, false),
        ], array_slice($users, 0, $max));
    }

    /**
     * @return list<array{tag: string, parent: string, title: string, time: string, user: string, avatar: Avatar, excerpt: string, url: string}>
     */
    public function recentComments(int $max): array
    {
        return array_map(function (array $comment): array {
            $author = (string)($comment['user'] ?? '');

            return [
                'tag' => (string)$comment['tag'],
                'parent' => (string)$comment['parent'],
                'title' => $this->titleOf((string)$comment['parent']),
                'time' => (string)$comment['time'],
                'user' => $author,
                'avatar' => $this->avatarService->forName($author),
                'excerpt' => $this->excerpt(PageBody::content(PageBody::decode($comment['body'] ?? null))),
                'url' => $this->urlFormatter->href('', (string)$comment['parent'], 'show_comments=1', false)
                    . '#' . (string)$comment['tag'],
            ];
        }, $this->readableOnly(
            $this->commentService->getRecentComments($max * self::ACL_OVERFETCH),
            'parent',
            $max
        ));
    }

    /**
     * @return list<array{value: string, total: int, url: string}>
     */
    public function keywords(int $max): array
    {
        return array_map(fn (array $keyword): array => $keyword + [
            'url' => $this->urlFormatter->href('', 'search', ['tags' => $keyword['value']], false),
        ], $this->tagsManager->mostUsed($max));
    }

    /**
     * Every page the reader may read, by first letter, capped.
     *
     * @return array{letters: array<string, list<array{tag: string, url: string}>>, total: int, shown: int}
     */
    public function pageIndex(): array
    {
        $readable = $this->aclService->readableFilter();
        $rows = $this->dbService->loadAll(
            'SELECT tag FROM' . $this->dbService->prefixTable('pages')
            . "WHERE latest = 'Y' AND parent = ''"
            . ($readable->isEmpty() ? '' : ' AND ' . $readable->sql)
            . ' ORDER BY tag',
            $readable->params
        );

        $letters = [];
        foreach (array_slice($rows, 0, self::INDEX_CAP) as $row) {
            $tag = (string)$row['tag'];
            $first = mb_strtoupper(mb_substr($tag, 0, 1));
            $letters[preg_match('/^\p{L}$/u', $first) === 1 ? $first : '#'][] = [
                'tag' => $tag,
                'url' => $this->urlFormatter->href('', $tag, null, false),
            ];
        }
        ksort($letters);

        return [
            'letters' => $letters,
            'total' => count($rows),
            'shown' => min(count($rows), self::INDEX_CAP),
        ];
    }

    /**
     * Every content the reader may read that came from elsewhere, with the form it fills, by address.
     *
     * @return list<array{tag: string, source: string, time: string, form: string}>
     */
    public function imported(): array
    {
        $readable = $this->aclService->readableTagFilter('t.resource');

        return array_map(
            static fn (array $row): array => [
                'tag' => (string)$row['tag'],
                'source' => (string)$row['source'],
                'time' => (string)$row['time'],
                'form' => (string)$row['form'],
            ],
            $this->dbService->loadAll(
                "SELECT t.resource AS tag, t.value AS source, p.{$this->dbService->quoteIdentifier('time')} AS time,
                 {$this->dbService->jsonExtract('p.body', '$.form_id')} AS form
                 FROM {$this->dbService->prefixTable('triples')} t
                 INNER JOIN {$this->dbService->prefixTable('pages')} p ON p.tag = t.resource AND p.latest = 'Y'
                 WHERE t.property = ?"
                . ($readable->isEmpty() ? '' : ' AND ' . $readable->sql)
                . ' ORDER BY t.value',
                [TripleStore::SOURCE_URL_URI, ...$readable->params]
            )
        );
    }

    /**
     * Those contents grouped by the site they came from, the site that brought most first.
     *
     * @param list<array{tag: string, source: string, time: string, form: string}> $imported
     *
     * @return list<array{origin: string, total: int, lastImport: string, entries: list<array{tag: string, source: string, time: string, form: string}>}>
     */
    public static function byOrigin(array $imported): array
    {
        $grouped = [];
        foreach ($imported as $entry) {
            $grouped[self::originOf($entry['source'])][] = $entry;
        }
        $origins = [];
        foreach ($grouped as $origin => $entries) {
            $origins[] = [
                'origin' => (string)$origin,
                'total' => count($entries),
                'lastImport' => max(array_column($entries, 'time')),
                'entries' => $entries,
            ];
        }
        usort($origins, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return $origins;
    }

    /**
     * The feeds and API links the dashboard offers.
     *
     * @return array<string, mixed>
     */
    public function exportLinks(): array
    {
        $feeds = [];
        if ($this->pageManager->tagExists('DerniersChangementsRSS')) {
            $feeds[] = [
                'label' => _t('DASHBOARD_EXPORT_FEED_CHANGES'),
                'url' => $this->urlFormatter->href('', 'DerniersChangementsRSS', null, false),
            ];
        }
        $feeds[] = [
            'label' => _t('DASHBOARD_EXPORT_FEED_ENTRIES'),
            'url' => $this->urlFormatter->href('', 'api/entries/rss', null, false),
        ];

        return [
            'feeds' => $feeds,
            'fileLinks' => [
                [
                    'icon' => 'paperclip',
                    'label' => _t('DASHBOARD_EXPORT_FILES_LIST'),
                    'url' => $this->urlFormatter->href('', 'api/files', null, false),
                ],
                [
                    'icon' => 'code',
                    'label' => _t('DASHBOARD_EXPORT_API'),
                    'url' => $this->urlFormatter->href('', 'api', null, false),
                ],
            ],
        ];
    }

    /**
     * The rows whose Content the reader may read, capped at $max.
     *
     * @param array<mixed> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function readableOnly(array $rows, string $key, int $max): array
    {
        $readable = [];
        foreach ($rows as $row) {
            if (count($readable) === $max) {
                break;
            }
            if ($this->aclService->hasAccess('read', (string)($row[$key] ?? ''))) {
                $readable[] = $row;
            }
        }

        return $readable;
    }

    /** The site a source_url comes from: its host, plus the base path when the query string names the imported resource. */
    public static function originOf(string $sourceUrl): string
    {
        $parts = parse_url($sourceUrl);
        if (!is_array($parts) || empty($parts['host'])) {
            return $sourceUrl;
        }
        $origin = ($parts['scheme'] ?? 'https') . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }
        $path = rtrim((string)($parts['path'] ?? ''), '/');
        if (str_ends_with($path, '/index.php')) {
            $path = substr($path, 0, -strlen('/index.php'));
        }
        $depth = count(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
        if (empty($parts['query']) || $depth > self::ORIGIN_PATH_MAX_DEPTH) {
            return $origin;
        }

        return $origin . $path;
    }

    /** The title of a Content as the reader sees it, its tag when it has none. */
    private function titleOf(string $tag): string
    {
        $page = $this->pageManager->getOne($tag);

        return trim(html_entity_decode($page === null ? '' : $this->summary->title($page), ENT_QUOTES)) ?: $tag;
    }

    /** The first line of a comment, short enough to sit on one row. */
    private function excerpt(string $markup): string
    {
        $text = trim((string)preg_replace('/\s+/u', ' ', strip_tags($markup)));

        return mb_strlen($text) > 140 ? mb_substr($text, 0, 139) . '…' : $text;
    }
}
