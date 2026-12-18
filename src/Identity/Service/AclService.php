<?php

namespace YesWiki\Identity\Service;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\PageManager;
use YesWiki\Kernel\Database\SqlFragment;
use YesWiki\Kernel\Database\SqlParameters;
use YesWiki\Kernel\Service\CachesTheDatabase;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Search\Service\SearchIndexer;

class AclService implements CachesTheDatabase
{
    protected AuthenticationService $authenticationService;
    protected DbService $dbService;
    protected HibernationService $hibernationService;
    protected UserManager $userManager;
    protected ParameterBagInterface $params;
    protected ContainerInterface $container;

    /**
     * tag => privilege => ['page_tag' => string, 'privilege' => string, 'list' => mixed].
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    protected $cache;
    /**
     * tag => the `acls` sub-object of its `metadata`, as stored.
     *
     * @var array<string, array<string, string>>
     */
    private array $metadataAclsCache = [];
    /** @var array<string, string> */
    private array $commentedPages = [];

    public function __construct(
        AuthenticationService $authenticationService,
        DbService $dbService,
        UserManager $userManager,
        ParameterBagInterface $params,
        HibernationService $hibernationService,
        ContainerInterface $container
    ) {
        $this->authenticationService = $authenticationService;
        $this->dbService = $dbService;
        $this->userManager = $userManager;
        $this->params = $params;
        $this->hibernationService = $hibernationService;

        $this->container = $container;

        $this->cache = [];
    }

    public function startNewRequest(): void
    {
        $this->cache = [];
        $this->metadataAclsCache = [];
        $this->isAdminCache = [];
        $this->commentedPages = [];
    }

    /**
     * @var array<string, bool> per-request memo, user name => is admin
     */
    protected $isAdminCache = [];

    /**
     * Whether $user (default: the logged-in user) belongs to the admins group (historic Wiki::UserIsAdmin()).
     */
    public function isAdmin(?string $user = null): bool
    {
        if ($user === null) {
            $user = $this->authenticationService->getLoggedUser()['name'] ?? '';
        }
        if ($user === '') {
            return false;
        }
        if (!array_key_exists($user, $this->isAdminCache)) {
            $this->isAdminCache[$user] = $this->userManager->isInGroup(ADMIN_GROUP, $user, false);
        }

        return $this->isAdminCache[$user];
    }

    /** Whether the logged-in user owns the page $tag (default: the current page). */
    public function isOwner(string $tag = ''): bool
    {
        if (!$this->authenticationService->getLoggedUser()) {
            return false;
        }

        if (!$tag = trim($tag)) {
            $tag = $this->container->get(\YesWiki\Kernel\Service\PageContext::class)->getTag();
        }

        return $this->container->get(PageManager::class)->getOwner($tag)
            == $this->authenticationService->getLoggedUserName();
    }

    /**
     * @param string $tag
     * @param string $privilege
     * @param bool   $useDefaults
     *
     * @return array<string, mixed>|null ['page_tag' => ..., 'privilege' => ..., 'list' => ...], null when this page has no such privilege set
     */
    public function load($tag, $privilege, $useDefaults = true): ?array
    {
        if ($useDefaults && isset($this->cache[$tag][$privilege])) {
            return $this->cache[$tag][$privilege];
        }

        if ($useDefaults) {
            $this->cache[$tag] = [
                'read' => [
                    'page_tag' => $tag,
                    'privilege' => 'read',
                    'list' => $this->params->get('default_read_acl'),
                ],
                'write' => [
                    'page_tag' => $tag,
                    'privilege' => 'write',
                    'list' => $this->params->get('default_write_acl'),
                ],
                'comment' => [
                    'page_tag' => $tag,
                    'privilege' => 'comment',
                    'list' => $this->params->get('default_comment_acl'),
                ],
                AclOptions::SUGGEST => [
                    'page_tag' => $tag,
                    'privilege' => AclOptions::SUGGEST,
                    'list' => $this->params->has('default_suggest_acl') ? $this->params->get('default_suggest_acl') : '',
                ],
            ];
        } else {
            $this->cache[$tag] = [];
        }

        foreach ($this->readMetadataAcls($tag) as $priv => $list) {
            $this->cache[$tag][$priv] = [
                'page_tag' => $tag,
                'privilege' => $priv,
                'list' => $list,
            ];
        }

        if (isset($this->cache[$tag][$privilege])) {
            return $this->cache[$tag][$privilege];
        }

        return null;
    }

    /** Puts one entry per line in an ACL list, splitting entries joined by commas; comment lines stay whole. */
    public static function normalizeList(string $list): string
    {
        $entries = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $list)) as $line) {
            $line = trim($line);
            foreach (str_starts_with($line, '#') ? [$line] : explode(',', $line) as $entry) {
                $entry = trim($entry);
                if ($entry !== '') {
                    $entries[] = $entry;
                }
            }
        }

        return implode("\n", $entries);
    }

    /**
     * Saves several privileges in ONE metadata revision (ACLs are versioned with content, ADR-0002 -- privilege-by-privilege stamping would pile up a revision per privilege, e.g.
     *
     * @param string                $tag
     * @param array<string, string> $lists privilege => list
     */
    public function saveMany($tag, array $lists): void
    {
        if ($this->hibernationService->isWikiHibernated()) {
            throw new \Exception(_t('WIKI_IN_HIBERNATION'));
        }

        $acls = $this->readMetadataAcls($tag);
        foreach ($lists as $privilege => $list) {
            $list = self::normalizeList((string)$list);
            $acls[$privilege] = $list;
            $this->cache[$tag][$privilege] = [
                'page_tag' => $tag,
                'privilege' => $privilege,
                'list' => $list,
            ];
        }
        $this->writeMetadataAcls($tag, $acls);
    }

    /**
     * @param string $tag
     * @param string $privilege
     * @param string $list
     * @param bool   $appendAcl
     *
     * @return void
     */
    public function save($tag, $privilege, $list, $appendAcl = false)
    {
        if ($this->hibernationService->isWikiHibernated()) {
            throw new \Exception(_t('WIKI_IN_HIBERNATION'));
        }

        $list = self::normalizeList((string)$list);

        $acl = $this->load($tag, $privilege, false);

        if ($acl && $appendAcl) {
            $list = $acl['list'] . "\n" . $list;
        }

        $list = trim(str_replace("\r", '', $list));

        $acls = $this->readMetadataAcls($tag);
        $acls[$privilege] = $list;
        $this->writeMetadataAcls($tag, $acls);

        if ($list === '') {
            unset($this->cache[$tag]);

            return;
        }
        $this->cache[$tag][$privilege] = [
            'page_tag' => $tag,
            'privilege' => $privilege,
            'list' => $list,
        ];
    }

    /** Takes a user name out of every stored page ACL, so the name grants nothing once someone else registers it. */
    public function forgetUser(string $name): void
    {
        if ($name === '') {
            return;
        }
        $pages = $this->dbService->prefixTable('pages');
        $found = $this->dbService->strpos($this->dbService->jsonAsText('metadata'), '?');
        $rows = $this->dbService->loadAll("SELECT tag FROM {$pages} WHERE latest = 'Y' AND metadata IS NOT NULL AND {$found} > 0", [$name]);
        foreach ($rows as $row) {
            $tag = (string)$row['tag'];
            $changes = [];
            foreach ($this->readMetadataAcls($tag) as $privilege => $list) {
                $remaining = self::withoutUser((string)$list, $name);
                if ($remaining !== null) {
                    $changes[$privilege] = $remaining;
                }
            }
            if ($changes !== []) {
                $this->saveMany($tag, $changes);
            }
        }
    }

    /** The ACL list without the entries granting $name, '@admins' when nothing is left, or null when $name was not granted. */
    public static function withoutUser(string $list, string $name): ?string
    {
        $entries = explode("\n", self::normalizeList($list));
        $remaining = array_values(array_filter($entries, fn (string $entry) => $entry !== $name));
        if (count($remaining) === count($entries)) {
            return null;
        }

        return $remaining === [] ? '@' . ADMIN_GROUP : implode("\n", $remaining);
    }

    /**
     * @param string                    $tag        The page's WikiName
     * @param string|array<int, string> $privileges a privilege or several privileges to delete from database
     *
     * @return void
     */
    public function delete($tag, $privileges = ['read', 'write', 'comment', 'suggest'])
    {
        if ($this->hibernationService->isWikiHibernated()) {
            throw new \Exception(_t('WIKI_IN_HIBERNATION'));
        }
        if (!is_array($privileges)) {
            $privileges = [$privileges];
        }

        if ($this->dbService->loadSingle("SELECT 1 FROM {$this->dbService->prefixTable('pages')} WHERE tag = ? AND latest = 'Y' LIMIT 1", [$tag])) {
            $acls = $this->readMetadataAcls($tag);
            foreach ($privileges as $privilege) {
                unset($acls[$privilege]);
            }
            $this->writeMetadataAcls($tag, $acls);
        }

        if (isset($this->cache[$tag])) {
            unset($this->cache[$tag]);
        }
    }

    /**
     * Reads the `acls` sub-object of a page's `metadata` column (`['read' => '...', 'write' => '...', 'comment' => '...']`, only the privileges that have an explicit, non-default value set).
     *
     * @return array<string, string> privilege => list
     */
    private function readMetadataAcls(string $tag): array
    {
        if (array_key_exists($tag, $this->metadataAclsCache)) {
            return $this->metadataAclsCache[$tag];
        }

        $page = $this->container->get(PageManager::class)->getOne($tag, null, true, true);
        $metadata = $page['metadatas'] ?? null;

        return $this->metadataAclsCache[$tag] = is_array($metadata) ? ($metadata['acls'] ?? []) : [];
    }

    /** Forget what this page's stored ACLs were. */
    public function forget(string $tag): void
    {
        unset($this->metadataAclsCache[$tag], $this->cache[$tag], $this->commentedPages[$tag]);
    }

    /**
     * Writes the `acls` sub-object back into `metadata`, versioned the same way any other metadata change is (ADR-0002): marks the current revision non-latest and inserts a new one carrying `body`/`owner`/`parent` forward unchanged, alongside every other `metadata` key untouched.
     *
     * @param array<string, string> $acls privilege => list
     */
    private function writeMetadataAcls(string $tag, array $acls): void
    {
        $current = $this->dbService->loadSingle("SELECT * FROM {$this->dbService->prefixTable('pages')} WHERE tag = ? AND latest = 'Y' LIMIT 1", [$tag]);
        if (!$current) {
            throw new \Exception("Cannot set ACLs on '$tag': no such page");
        }

        $metadata = empty($current['metadata']) ? [] : (json_decode($current['metadata'], true) ?? []);
        $previousAcls = $metadata['acls'] ?? [];

        $acls = array_filter($acls, fn (string $list) => $list !== '');
        if ($acls === $previousAcls) {
            return;
        }
        $metadata['acls'] = $acls;

        unset($this->metadataAclsCache[$tag]);

        $this->dbService->transactional(function () use ($tag, $current, $metadata): void {
            $this->dbService->query('UPDATE' . $this->dbService->prefixTable('pages') . "SET latest = 'N' WHERE tag = ?", [$tag]);
            $this->insertAclRevision($tag, $current, $metadata);
        });

        $this->container->get(PageManager::class)->forget($tag);
        $this->container->get(SearchIndexer::class)->followRights($tag);
    }

    /**
     * The INSERT half of writeMetadataAcls()' revisioning.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $metadata
     */
    private function insertAclRevision(string $tag, array $current, array $metadata): void
    {
        $columns = [
            'tag' => (string)$tag,
            'owner' => (string)$current['owner'],
            $this->dbService->quoteIdentifier('user') => (string)$this->authenticationService->getLoggedUserName(),
            'latest' => 'Y',

            'body' => (string)$current['body'],

            $this->dbService->quoteIdentifier('type') => (string)($current['type'] ?? PageType::DEFAULT),
            'metadata' => json_encode($metadata),
        ];
        if (!empty($current['parent'])) {
            $columns['parent'] = (string)$current['parent'];
        }

        $names = array_keys($columns);
        $placeholders = array_fill(0, count($columns), '?');
        $names[] = $this->dbService->quoteIdentifier('time');
        $placeholders[] = $this->dbService->now();

        $this->dbService->query(
            'INSERT INTO' . $this->dbService->prefixTable('pages')
            . '(' . implode(', ', $names) . ') VALUES (' . implode(', ', $placeholders) . ')',
            array_values($columns)
        );
    }

    /**
     * Check if user has a privilege on page.
     *
     * @param string $privilege The privilege to check (read, write, comment)
     * @param string $tag       The page WikiName. Default to current page
     * @param string $user      The username. Default to current user.
     *
     * @return bool true if access granted, false if not
     */
    public function hasAccess($privilege, $tag = '', $user = '')
    {
        if ($tag == null || !$tag = trim($tag)) {
            $tag = $this->container->get(\YesWiki\Kernel\Service\PageContext::class)->getTag();
        }

        return $this->aclGrants((string)$privilege, (string)$tag, $user)
            || ($privilege === 'read' && !$user && $this->linkOpens((string)$tag));
    }

    /** Whether the visitor reads the page through a share link only, which shows neither its history nor its comments. */
    public function readsOnlyThroughALink(string $tag): bool
    {
        return !$this->aclGrants('read', $tag) && $this->linkOpens($tag);
    }

    /** Whether the visitor may edit what the page says: by its lists, or through a share link, which gives none of the other rights of `write`. */
    public function mayEditContent(string $tag = ''): bool
    {
        return $this->hasAccess('write', $tag) || $this->editsThroughALink($tag);
    }

    /** Whether the current person may suggest a change: they have an account, read the page, may not write it, and are in its `suggest` list. */
    public function maySuggest(string $tag): bool
    {
        $list = trim((string)($this->load($tag, AclOptions::SUGGEST)['list'] ?? ''));

        return $list !== ''
            && $list !== AclOptions::SUGGESTIONS_CLOSED
            && !empty($this->authenticationService->getLoggedUser())
            && $this->aclGrants('read', $tag)
            && !$this->mayEditContent($tag)
            && $this->check($list);
    }

    /** Whether only a share link lets the visitor edit the page. */
    public function editsThroughALink(string $tag = ''): bool
    {
        $tag = trim($tag) !== '' ? trim($tag) : (string)$this->container->get(\YesWiki\Kernel\Service\PageContext::class)->getTag();

        return !$this->hasAccess('write', $tag) && $this->container->get(ShareLinks::class)->opensToWrite($tag);
    }

    /** Whether this request may save the page: by its lists, or through a link once the editor has signed the edit. */
    public function maySaveContent(string $tag): bool
    {
        return $this->hasAccess('write', $tag) || $this->container->get(ShareLinks::class)->signedEdit($tag) !== null;
    }

    /** Whether a share link the visitor holds opens the page, or the page this file was uploaded from under the same read list. */
    private function linkOpens(string $tag): bool
    {
        $links = $this->container->get(ShareLinks::class);
        if ($links->opens($tag)) {
            return true;
        }
        if (!$links->anyHeld()) {
            return false;
        }
        $pages = $this->container->get(PageManager::class);
        if ($pages->typeOf($tag) !== PageType::FILE) {
            return false;
        }
        $source = (string)($pages->getOne($tag, null, true, true)['body']['uploaded_from'] ?? '');

        return $source !== ''
            && ($this->load($tag, 'read')['list'] ?? null) === ($this->load($source, 'read')['list'] ?? null)
            && $links->opens($source);
    }

    /** Whether the page's own lists grant a privilege, share links left aside. */
    private function aclGrants(string $privilege, string $tag, ?string $user = ''): bool
    {
        if (!$user) {
            $loggedUser = $this->authenticationService->getLoggedUser();
            $user = $loggedUser['name'] ?? '';
        }

        if ($privilege === 'read' && !$this->mayReadWhatACommentHangsOn($tag, $user)) {
            return false;
        }

        $acl = $this->load($tag, $privilege);

        if ($acl === null) {
            return false;
        } elseif (isset($acl['list']) && (
            $acl['list'] === 'comments-closed'
                || (
                    $acl['list'] === '*' && $privilege === 'comment' && empty($user)
                )
        )) {
            return false;
        }

        if ($this->isOwner($tag)) {
            return true;
        }

        $access = $this->check($acl['list'], $user);

        return $access;
    }

    /** Whether $user may read the page a comment hangs on, through all its replies; true for a page that is not a comment, false once that page is gone. */
    private function mayReadWhatACommentHangsOn(string $tag, string $user): bool
    {
        $seen = [$tag => true];
        $root = $tag;
        while (($parent = $this->commentedPage($root)) !== '') {
            if (isset($seen[$parent])) {
                return false;
            }
            $seen[$parent] = true;
            $root = $parent;
        }

        return $root === $tag
            || ($this->container->get(PageManager::class)->getOne($root, null, true, true) !== null && $this->aclGrants('read', $root, $user));
    }

    /** The page a comment is posted on, '' for a page that is not a comment. */
    private function commentedPage(string $tag): string
    {
        if (!preg_match('/^comment\d+$/i', $tag)) {
            return '';
        }

        return $this->commentedPages[$tag] ??= (string)($this->dbService->loadSingle(
            'SELECT parent FROM ' . $this->dbService->prefixTable('pages') . " WHERE tag = ? AND latest = 'Y'",
            [$tag]
        )['parent'] ?? '');
    }

    /**
     * Checks if some $user satisfies the given $acl.
     *
     * @param mixed        $acl
     *                                   The acl to check, in the same format than for pages ACL's.
     *                                   Typed loosely on purpose: the `hasAcl` Twig helper and
     *                                   getPageACL() both hand over whatever the caller holds, and
     *                                   anything that is not a string is treated as an empty acl,
     *                                   which denies access rather than granting it.
     * @param string       $user
     *                                   The name of the user that must satisfy the ACL. By default
     *                                   the current remote user.
     * @param bool         $adminCheck
     *                                   Check if user is in admins groups
     *                                   Default true
     * @param string       $tag
     *                                   The name of the page or form to be tested when $acl contains '%'.
     *                                   By Default ''
     * @param string       $mode
     *                                   Mode for cases when $acl contains '%'
     *                                   Default '', standard case. $mode = 'creation', the test returns true
     *                                   even if the user is connected
     * @param list<string> $formerGroups
     *                                   to avoid loops we keep track of former calls
     *
     * @return bool True if the $user satisfies the $acl, false otherwise
     */
    public function check($acl, $user = null, $adminCheck = true, $tag = '', $mode = '', $formerGroups = [])
    {
        if (!$user) {
            $user = $this->authenticationService->getLoggedUser();
            $username = !empty($user['name']) ? $user['name'] : null;
        } else {
            $username = $user;
        }

        if ($adminCheck && !empty($username) && $this->isAdmin($username)) {
            return true;
        }

        $acl = is_string($acl) ? self::normalizeList($acl) : '';
        $result = false;

        foreach (explode("\n", $acl) as $line) {
            $line = trim($line);

            if (preg_match('/^[!](.*)$/', $line, $matches)) {
                $std_response = false;
                $line = $matches[1];
            } else {
                $std_response = true;
            }

            if ($line) {
                switch ($line[0]) {
                    case '#':
                        break;
                    case '*':
                        $result = $std_response;
                        break;
                    case '+':
                        $result = (!empty($username) && $this->userManager->getOneByName($username)) ? $std_response : !$std_response;
                        break;
                    case '%':
                        if ($mode == 'creation') {
                            $result = $std_response;
                        } elseif ($tag == '') {
                            $result = false;
                        } else {
                            $result = $this->isOwner($tag) ? $std_response : !$std_response;
                        }
                        break;
                    case '@':
                        $gname = substr($line, 1);

                        if ($gname) {
                            if (in_array($gname, $formerGroups)) {
                                $this->container->get(\YesWiki\Kernel\Service\FlashMessageService::class)->setMessage('Error group ' . $gname . ' inside same groups, inception was a bad movie');
                                $result = false;
                            } else {
                                if (!empty($username)
                                && $this->userManager->isInGroup(
                                    $gname,
                                    $username,
                                    false,
                                    array_merge($formerGroups, [$gname])
                                )
                                ) {
                                    $result = $std_response;
                                } else {
                                    $result = !$std_response;
                                }
                            }
                        } else {
                            $result = false;
                        }
                        break;
                    default:
                        if (!empty($username) && $line == $username) {
                            $result = $std_response;
                        } else {
                            $result = !$std_response;
                        }
                }
                if ($result) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The "may the current user read this row?" predicate, ready to paste after a WHERE.
     *
     * Empty for an admin, and for a wiki whose ACLs let everyone read everything -- a caller pastes it only when `isEmpty()` says there is something to paste. Every listing that selects pages straight from the table goes through this rather than repeating the isAdmin() check.
     */
    public function readableFilter(): SqlFragment
    {
        return $this->isAdmin() ? SqlFragment::empty() : $this->updateRequestWithACL();
    }

    /**
     * The same read filter, for a query over a table that names pages rather than holding them -- the keyword index, say, whose `resource` is a page tag.
     *
     * A row naming no page at all is kept: an ACL says who may read a page, and there is no page here to say it about. Only rows naming a page the user may not read are dropped.
     */
    public function readableResourceFilter(string $column = 'resource'): SqlFragment
    {
        $readable = $this->readableFilter();
        if ($readable->isEmpty()) {
            return SqlFragment::empty();
        }

        $pages = $this->dbService->prefixTable('pages');

        return SqlFragment::of(
            "({$column} NOT IN (SELECT tag FROM {$pages} WHERE latest = 'Y')"
            . " OR {$column} IN (SELECT tag FROM {$pages} WHERE latest = 'Y' AND " . $readable->sql . '))',
            $readable->params
        );
    }

    /** The read filter over a column naming pages, dropping rows whose page is missing or unreadable. */
    public function readableTagFilter(string $column = 'tag'): SqlFragment
    {
        $readable = $this->readableFilter();
        if ($readable->isEmpty()) {
            return SqlFragment::empty();
        }

        $pages = $this->dbService->prefixTable('pages');

        return SqlFragment::of(
            "{$column} IN (SELECT tag FROM {$pages} WHERE latest = 'Y' AND " . $readable->sql . ')',
            $readable->params
        );
    }

    /** The read predicate over the latest rows of `pages`, with the values it binds. */
    public function updateRequestWithACL(): SqlFragment
    {
        $acl = $this->dbService->jsonExtract('metadata', '$.acls.read');

        return $this->buildReadAclPredicate($acl, 'owner', $this->dbService->prefixTable('pages') . " WHERE latest = 'Y'", "{$acl} IS NULL");
    }

    /** The read predicate over a table whose column holds read ACLs as text, '' meaning `default_read_acl`. */
    public function aclColumnPredicate(string $aclColumn, string $ownerColumn, string $table): SqlFragment
    {
        return $this->buildReadAclPredicate($aclColumn, $ownerColumn, $table, "{$aclColumn} = ''");
    }

    /** The comments whose thread starts on a page the reader may read; empty for an admin. */
    public function readableCommentFilter(string $tagColumn): SqlFragment
    {
        $readable = $this->readableFilter();
        if ($readable->isEmpty()) {
            return SqlFragment::empty();
        }

        $pages = $this->dbService->prefixTable('pages');

        return SqlFragment::of(
            "{$tagColumn} IN (WITH RECURSIVE readable_comments(tag) AS ("
            . "SELECT c.tag FROM {$pages} c WHERE c.latest = 'Y' AND c.parent IN ("
            . "SELECT tag FROM {$pages} WHERE latest = 'Y' AND parent = '' AND tag <> '' AND {$readable->sql})"
            . " UNION SELECT r.tag FROM {$pages} r INNER JOIN readable_comments t ON r.parent = t.tag WHERE r.latest = 'Y'"
            . ') SELECT tag FROM readable_comments)',
            $readable->params
        );
    }

    /**
     * Reads the distinct ACLs of $source and keeps the rows whose list check() grants, so that listing and opening follow one rule.
     *
     * @param string $source    the table the ACLs are read from, with its condition if any
     * @param string $isDefault SQL telling a row that has no ACL of its own
     */
    private function buildReadAclPredicate(string $readAclExpr, string $ownerColumn, string $source, string $isDefault): SqlFragment
    {
        $exactAcl = $this->dbService->dialect()->exactText($readAclExpr);
        $granted = [];
        foreach ($this->dbService->loadAll("SELECT DISTINCT {$exactAcl} AS acl FROM {$source}") as $row) {
            $acl = (string)($row['acl'] ?? '');
            if ($acl !== '' && $this->check($acl)) {
                $granted[] = $acl;
            }
        }

        $clauses = [];
        $default = $this->params->has('default_read_acl') ? $this->params->get('default_read_acl') : '*';
        if ($this->check(is_string($default) ? $default : '*')) {
            $clauses[] = SqlFragment::of("({$isDefault})");
        }
        if ($granted !== []) {
            $clauses[] = SqlFragment::of("{$exactAcl} IN (" . SqlParameters::placeholders(count($granted)) . ')', $granted);
        }
        $userName = (string)($this->authenticationService->getLoggedUser()['name'] ?? '');
        if ($userName !== '') {
            $clauses[] = SqlFragment::of($this->dbService->dialect()->exactText($ownerColumn) . ' = ?', [$userName]);
        }

        return $clauses === [] ? SqlFragment::of('(1 = 0)') : SqlFragment::all(' OR ', ...$clauses)->wrappedIn('(', ')');
    }
}
