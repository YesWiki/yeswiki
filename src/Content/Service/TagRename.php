<?php

namespace YesWiki\Content\Service;

use Symfony\Component\Messenger\MessageBusInterface;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Field\EnumField;
use YesWiki\Content\Message\RewriteRenamedTag;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Routing\ReservedTags;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\Journal;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\TripleStore;

/**
 * A page or an entry takes another tag (webdav 22): the rows, triples and search index follow at once, the old tag stays as an
 * alias that redirects and that nothing else may take, and what names the old tag inside texts is put right by the queue.
 */
class TagRename
{
    public const ALIAS_PROPERTY = PageManager::ALIAS_PROPERTY;

    public const DEFAULT_ALIAS_DAYS = 30;

    public const RENAMEABLE = [PageType::PAGE, PageType::ENTRY];

    /** @var array<string, list<string>> */
    private array $entryKeys = [];

    private const LINK_PARAMETERS = 'link|page|pagetag|tag|parent|redirect|url|incomingurl';

    public function __construct(
        private readonly DbService $db,
        private readonly PageManager $pages,
        private readonly TripleStore $triples,
        private readonly AclService $acls,
        private readonly RuntimeConfig $config,
        private readonly Journal $journal,
        private readonly MessageBusInterface $bus,
        private readonly FormManager $forms,
    ) {
    }

    /** Whether the person signed in may give that Content another tag: its owner or an admin, for a page or an entry. */
    public function mayRename(string $tag): bool
    {
        return in_array($this->pages->typeOf($tag), self::RENAMEABLE, true)
            && !$this->pages->isTrashed($tag)
            && ($this->acls->isAdmin() || $this->acls->isOwner($tag));
    }

    /** Why that Content cannot take that tag, null when it can. */
    public function refusal(string $tag, string $newTag): ?string
    {
        return match (true) {
            !$this->mayRename($tag) => _t('RENAME_NOT_ALLOWED'),
            $tag === (string)$this->config['root_page'] => _t('RENAME_HOME_PAGE'),
            !PageManager::isReachableTag($newTag) => _t('RENAME_INVALID_TAG'),
            ReservedTags::isReserved($newTag) => _t('RESERVED_TAG_CANNOT_BE_USED', ['tag' => $newTag]),
            $this->pages->tagExists($newTag) => _t('BAZ_ENTRY_TAG_ALREADY_USED', ['tag' => $newTag]),
            ($this->aliases()[$newTag]['to'] ?? $tag) !== $tag => _t('RENAME_FORMER_TAG', ['tag' => $newTag]),
            default => null,
        };
    }

    /** Gives the Content its new tag and leaves an alias behind, kept for `tag_alias_days` unless $permanent. */
    public function rename(string $tag, string $newTag, bool $permanent = false): void
    {
        $refusal = $this->refusal($tag, $newTag);
        if ($refusal !== null) {
            throw new \DomainException($refusal);
        }
        $alias = ['to' => $newTag, 'at' => time(), 'until' => $this->endOfAlias($permanent), 'rewritten' => false];
        $pages = $this->db->prefixTable('pages');
        $triples = $this->db->prefixTable('triples');

        $this->db->transactional(function () use ($tag, $newTag, $alias, $pages, $triples): void {
            $this->pages->renameTag($tag, $newTag);
            foreach ($this->db->loadAll("SELECT id, body FROM {$pages} WHERE tag = ? AND {$this->db->quoteIdentifier('type')} = ?", [$newTag, PageType::ENTRY]) as $row) {
                $this->db->query("UPDATE {$pages} SET body = ? WHERE id = ?", [PageBody::encode(['tag' => $newTag] + PageBody::decode($row['body'])), $row['id']]);
            }
            $this->db->query("DELETE FROM {$triples} WHERE resource = ? AND property = ?", [$newTag, self::ALIAS_PROPERTY]);
            $this->db->query("UPDATE {$triples} SET resource = ? WHERE resource = ?", [$newTag, $tag]);
            foreach ($this->aliases() as $former => $known) {
                if ($known['to'] === $tag && $former !== $newTag) {
                    $this->store($former, ['to' => $newTag] + $known);
                }
            }
            $this->store($tag, $alias);
        });
        foreach ([$tag, $newTag] as $one) {
            $this->pages->forget($one);
            $this->triples->forget($one, '');
            $this->acls->forget($one);
        }
        $this->journal->audit('content.rename', $newTag, ['from' => $tag]);
        $this->bus->dispatch(new RewriteRenamedTag($tag, $newTag));
    }

    /** The tag a former tag leads to now, null when it is no alias or a Content took the tag since. */
    public function target(string $tag): ?string
    {
        $stored = $tag === '' ? null : $this->triples->getOne($tag, self::ALIAS_PROPERTY, '', '');
        $to = $stored === null ? null : json_decode($stored, true)['to'] ?? null;

        return is_string($to) && !$this->pages->tagExists($tag) && $this->pages->tagExists($to) ? $to : null;
    }

    /** @return array<string, array{to: string, at: int, until: ?int, rewritten: bool}> every alias, by former tag */
    public function aliases(): array
    {
        $aliases = [];
        foreach ($this->triples->getMatching(null, self::ALIAS_PROPERTY, null, '=', '=', '=') as $row) {
            $alias = json_decode((string)$row['value'], true);
            if (is_array($alias) && is_string($alias['to'] ?? null)) {
                $aliases[(string)$row['resource']] = [
                    'to' => $alias['to'],
                    'at' => (int)($alias['at'] ?? 0),
                    'until' => isset($alias['until']) ? (int)$alias['until'] : null,
                    'rewritten' => (bool)($alias['rewritten'] ?? false),
                ];
            }
        }
        ksort($aliases);

        return $aliases;
    }

    /** Notes that nothing in the wiki names the former tag any more, so its alias may end. */
    public function markRewritten(string $tag): void
    {
        $alias = $this->aliases()[$tag] ?? null;
        if ($alias !== null) {
            $this->store($tag, ['rewritten' => true] + $alias);
        }
    }

    /** Drops the aliases past their time whose links are all rewritten, and those whose tag a Content took; how many. */
    public function purgeExpired(): int
    {
        $expired = array_filter(
            $this->aliases(),
            fn (array $alias, string $tag): bool => $this->pages->tagExists($tag) || ($alias['rewritten'] && $alias['until'] !== null && $alias['until'] < time()),
            ARRAY_FILTER_USE_BOTH
        );
        array_map($this->drop(...), array_keys($expired));

        return count($expired);
    }

    /** How many days an alias lasts, 0 when it lasts until somebody frees it. */
    public function aliasDays(): int
    {
        return max(0, (int)($this->config['tag_alias_days'] ?? self::DEFAULT_ALIAS_DAYS));
    }

    /** Gives a former tag back to whoever wants it; false while texts still name it or when it is no alias. */
    public function free(string $tag): bool
    {
        if (!($this->aliases()[$tag]['rewritten'] ?? false)) {
            return false;
        }
        $this->drop($tag);
        $this->journal->audit('content.alias.free', $tag);

        return true;
    }

    /** Keeps an alias for good, or for the usual time counted from now; false when it is no alias. */
    public function keep(string $tag, bool $permanent): bool
    {
        $alias = $this->aliases()[$tag] ?? null;
        if ($alias !== null) {
            $this->store($tag, ['until' => $this->endOfAlias($permanent)] + $alias);
        }

        return $alias !== null;
    }

    /**
     * Rewrites what names the former tag in the revisions whose id is in ]$after, $upTo], to the last one when null; the tags of the current ones it changed.
     *
     * @return list<string>
     */
    public function rewriteRevisions(string $tag, string $newTag, int $after, ?int $upTo): array
    {
        $pages = $this->db->prefixTable('pages');
        $rows = $this->db->loadAll(
            "SELECT id, tag, body, latest, {$this->db->quoteIdentifier('type')} AS kind FROM {$pages} WHERE id > ?" . ($upTo === null ? '' : ' AND id <= ?') . ' AND ' . $this->db->strpos($this->db->jsonAsText('body'), '?') . ' > 0',
            $upTo === null ? [$after, $tag] : [$after, $upTo, $tag]
        );
        $changed = [];
        foreach ($rows as $row) {
            $body = PageBody::decode($row['body']);
            $rewritten = $this->rewritten($body, $tag, $newTag, $this->exactKeys((string)$row['kind'], $body));
            if ($rewritten !== $body) {
                $this->db->query("UPDATE {$pages} SET body = ? WHERE id = ?", [PageBody::encode($rewritten), $row['id']]);
                if ($row['latest'] === 'Y') {
                    $changed[] = (string)$row['tag'];
                }
            }
        }

        return $changed;
    }

    /** Points at the new tag the triples whose whole value is the former one. */
    public function rewriteTriples(string $tag, string $newTag): void
    {
        $this->db->query("UPDATE {$this->db->prefixTable('triples')} SET value = ? WHERE value = ? AND property <> ?", [$newTag, $tag, self::ALIAS_PROPERTY]);
    }

    /** The id of the revision $count revisions after that one, null when fewer are left. */
    public function revisionAfter(int $after, int $count): ?int
    {
        $row = $this->db->loadSingle("SELECT id FROM {$this->db->prefixTable('pages')} WHERE id > ? ORDER BY id LIMIT 1 OFFSET " . max(0, $count - 1), [$after]);

        return $row === null ? null : (int)$row['id'];
    }

    /** One text with its links and action parameters pointed at the new tag. */
    public static function rewrittenText(string $text, string $tag, string $newTag): string
    {
        $old = preg_quote($tag, '~');
        $text = (string)preg_replace('~(\]\(|href=["\']\??)' . $old . '(?=[)#?/&"\'\s])~u', '${1}' . addcslashes($newTag, '\\$'), $text);

        return (string)preg_replace_callback('~\{\{[^{}]*\}\}~su', static fn (array $call): string => (string)preg_replace(
            '~(\b(?:' . self::LINK_PARAMETERS . ')=["\'])' . $old . '(?=["\'#?/&])~u',
            '${1}' . addcslashes($newTag, '\\$'),
            $call[0]
        ), $text);
    }

    /**
     * @param array<array-key, mixed> $body
     * @param list<string>            $exactKeys the keys whose value is a tag or a list of tags
     *
     * @return array<array-key, mixed>
     */
    private function rewritten(array $body, string $tag, string $newTag, array $exactKeys): array
    {
        foreach ($body as $key => $value) {
            if (is_array($value)) {
                $body[$key] = $this->rewritten($value, $tag, $newTag, $exactKeys);
            } elseif (is_string($value) && in_array($key, $exactKeys, true)) {
                $body[$key] = implode(',', array_map(static fn (string $one): string => trim($one) === $tag ? $newTag : $one, explode(',', $value)));
            } elseif (is_string($value) && str_contains($value, $tag)) {
                $body[$key] = self::rewrittenText($value, $tag, $newTag);
            }
        }

        return $body;
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return list<string> the keys of a body that hold tags: a menu's links, an entry's fields that pick entries
     */
    private function exactKeys(string $type, array $body): array
    {
        if ($type === PageType::MENU) {
            return ['link'];
        }
        if ($type !== PageType::ENTRY) {
            return [];
        }
        $form = (string)($body['form_id'] ?? '');

        return $this->entryKeys[$form] ??= array_values(array_map(
            static fn (EnumField $field): string => (string)$field->getPropertyName(),
            array_filter($this->forms->getOne($form)['prepared'] ?? [], static fn ($field): bool => $field instanceof EnumField && $field->isEnumEntryField())
        ));
    }

    private function endOfAlias(bool $permanent): ?int
    {
        return $permanent || $this->aliasDays() === 0 ? null : time() + $this->aliasDays() * 86400;
    }

    private function drop(string $tag): void
    {
        $this->db->query("DELETE FROM {$this->db->prefixTable('triples')} WHERE resource = ? AND property = ?", [$tag, self::ALIAS_PROPERTY]);
        $this->triples->forget($tag, '');
    }

    /** @param array<string, mixed> $alias */
    private function store(string $tag, array $alias): void
    {
        $this->db->query("DELETE FROM {$this->db->prefixTable('triples')} WHERE resource = ? AND property = ?", [$tag, self::ALIAS_PROPERTY]);
        $this->triples->create($tag, self::ALIAS_PROPERTY, (string)json_encode($alias), '', '');
        $this->triples->forget($tag, '');
    }
}
