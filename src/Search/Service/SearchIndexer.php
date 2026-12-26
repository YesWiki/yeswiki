<?php

namespace YesWiki\Search\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\MessageBusInterface;
use YesWiki\Content\Entity\ContentTypeSchema;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Kernel\Database\SqlParameters;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\Queue\QueueStatistics;
use YesWiki\Search\Entity\IndexedContent;
use YesWiki\Search\Entity\IndexesContent;
use YesWiki\Search\Message\ReindexContent;

/**
 * Writes the search index (ticket 18 / ADR-0015). Whatever needs a Content reindexed sends one
 * ReindexContent per Content to the background queue (ADR-0030), whose consumer runs index().
 */
class SearchIndexer
{
    /** How many times a rewrite of the index is replayed after the engine picks it as a deadlock victim. */
    private const CONFLICT_ATTEMPTS = 3;

    private DbService $dbService;
    private SearchIndexSchema $schema;
    private SearchableTextExtractor $extractor;
    private MessageBusInterface $bus;
    private QueueStatistics $queue;
    /** @var iterable<IndexesContent> */
    private iterable $listeners;
    private ?LoggerInterface $logger;

    /**
     * @param iterable<IndexesContent> $listeners
     */
    public function __construct(
        DbService $dbService,
        SearchIndexSchema $schema,
        SearchableTextExtractor $extractor,
        MessageBusInterface $bus,
        QueueStatistics $queue,
        #[AutowireIterator('yeswiki.search_index_listener')]
        iterable $listeners = [],
        ?LoggerInterface $logger = null,
    ) {
        $this->dbService = $dbService;
        $this->schema = $schema;
        $this->extractor = $extractor;
        $this->bus = $bus;
        $this->queue = $queue;
        $this->listeners = $listeners;
        $this->logger = $logger;
    }

    /** Bring one Content's index rows up to date, then tell the listeners (a listener that throws fails the indexing, so the queue retries it). */
    public function index(string $tag): void
    {
        if (!$this->schema->exists()) {
            return;
        }

        $row = null;
        $contents = [];
        $this->dbService->transactional(function () use ($tag, &$row, &$contents): void {
            $row = $this->selectLatest($tag, $this->dbService->dialect()->lockRowsClause());
            $this->deleteRows($tag);
            $contents = $row ? $this->extractor->extractAll($row) : [];
            $this->write($contents);
        }, self::CONFLICT_ATTEMPTS);

        foreach ($this->listeners as $listener) {
            $listener->indexed($tag, $row ?: null, $contents);
        }
    }

    /**
     * The raw `pages` row index() reads: the latest revision, null when the Content is gone.
     *
     * @return array<string, mixed>|null
     */
    public function latestRow(string $tag): ?array
    {
        return $this->selectLatest($tag, '') ?: null;
    }

    /** Remove a Content from the index entirely -- it was deleted. */
    public function delete(string $tag): void
    {
        if (!$this->schema->exists()) {
            return;
        }
        $this->deleteRows($tag);

        foreach ($this->listeners as $listener) {
            try {
                $listener->deleted($tag);
            } catch (\Throwable $e) {
                $this->logger?->error('Search index listener ' . $listener::class . " failed on deleting \"{$tag}\"", ['exception' => $e]);
            }
        }
    }

    /** Puts a Content's read ACL and owner in its rows at once, then queues the rest of its reindexing. */
    public function followRights(string $tag): void
    {
        if (!$this->schema->exists()) {
            return;
        }
        $row = $this->dbService->loadSingle(
            "SELECT owner, metadata FROM {$this->dbService->prefixTable('pages')} WHERE tag = ? AND latest = 'Y' LIMIT 1",
            [$tag]
        );
        if ($row === null) {
            return;
        }
        $this->dbService->query(
            "UPDATE {$this->schema->table()} SET page_read_acl = ?, owner = ? WHERE tag = ?",
            [$this->extractor->readAclOf($row), (string)($row['owner'] ?? ''), $tag]
        );
        $this->enqueue([$tag]);
    }

    /** Follow a rename. */
    public function rename(string $oldTag, string $newTag): void
    {
        if (!$this->schema->exists()) {
            return;
        }
        $this->dbService->query(
            "UPDATE {$this->schema->table()} SET tag = ? WHERE tag = ?",
            [$newTag, $oldTag]
        );

        $this->dbService->query(
            "UPDATE {$this->schema->keywordsTable()} SET tag = ? WHERE tag = ?",
            [$newTag, $oldTag]
        );

        $this->enqueue([$newTag]);

        foreach ($this->listeners as $listener) {
            try {
                $listener->renamed($oldTag, $newTag);
            } catch (\Throwable $e) {
                $this->logger?->error('Search index listener ' . $listener::class . " failed on renaming \"{$oldTag}\" to \"{$newTag}\"", ['exception' => $e]);
            }
        }
    }

    /**
     * Ask the queue to reindex these Contents, one message each.
     *
     * @param list<string> $tags
     */
    public function enqueue(array $tags): void
    {
        if (!$this->schema->exists()) {
            return;
        }

        foreach (array_unique($tags) as $tag) {
            $this->bus->dispatch(new ReindexContent($tag));
        }
    }

    /** Queue every Content a form describes -- what a form save or delete costs. */
    public function enqueueForm(string $formId): int
    {
        if (!$this->schema->exists() || $formId === '') {
            return 0;
        }

        $types = $this->typesDescribedBy($formId);
        if ($types !== []) {
            return $this->enqueueLatest($this->dbService->quoteIdentifier('type') . ' IN (' . SqlParameters::placeholders(count($types)) . ')', $types);
        }

        $formIdExpr = $this->dbService->jsonExtract('body', '$.form_id');

        return $this->enqueueLatest("{$formIdExpr} = ?", [$formId]);
    }

    /** Queue every Content in the wiki. */
    public function enqueueEverything(): int
    {
        if (!$this->schema->exists()) {
            return 0;
        }

        return $this->enqueueLatest();
    }

    /** Drops the rows of Contents that no longer have a current version. */
    public function forgetDeleted(): void
    {
        if (!$this->schema->exists()) {
            return;
        }
        foreach ([$this->schema->table(), $this->schema->keywordsTable()] as $table) {
            $this->dbService->query("DELETE FROM {$table} WHERE tag NOT IN (SELECT tag FROM {$this->dbService->prefixTable('pages')} WHERE latest = 'Y')");
        }
    }

    /** How many Contents the index currently holds. */
    public function indexedCount(): int
    {
        if (!$this->schema->exists()) {
            return 0;
        }

        return (int)$this->dbService->scalar("SELECT COUNT(DISTINCT tag) FROM {$this->schema->table()}", 0);
    }

    /** How many Contents wait to be reindexed -- what "index building, N of M" counts down. */
    public function pending(): int
    {
        return $this->queue->waitingOfType(ReindexContent::class);
    }

    /** @return list<string> the types of Content a built-in form describes, none for an ordinary form */
    private function typesDescribedBy(string $formId): array
    {
        $forms = $this->dbService->loadAll(
            "SELECT body FROM {$this->dbService->prefixTable('pages')} WHERE latest = 'Y' AND {$this->dbService->quoteIdentifier('type')} = ?",
            [PageType::FORM]
        );
        foreach ($forms as $form) {
            $body = PageBody::decode($form['body'] ?? null);
            $contentType = (string)($body[ContentTypeSchema::CONTENT_TYPE] ?? '');
            if ((string)($body['id'] ?? '') === $formId && ContentTypeSchema::isBuiltIn($contentType)) {
                return $contentType === PageType::PAGE ? [PageType::PAGE, PageType::COMMENT] : [$contentType];
            }
        }

        return [];
    }

    /**
     * Queues the latest revision of every Content that matches, and answers how many.
     *
     * @param list<string> $parameters
     */
    private function enqueueLatest(string $condition = '', array $parameters = []): int
    {
        $rows = $this->dbService->loadAll(
            "SELECT DISTINCT tag FROM {$this->dbService->prefixTable('pages')} WHERE latest = 'Y'"
            . ($condition === '' ? '' : " AND {$condition}"),
            $parameters
        );

        $tags = array_map(static fn (array $row): string => (string)$row['tag'], $rows);
        $this->enqueue($tags);

        return count($tags);
    }

    /** @return array<string, mixed>|null */
    private function selectLatest(string $tag, string $lock): ?array
    {
        return $this->dbService->loadSingle(
            "SELECT tag, body, owner, {$this->dbService->quoteIdentifier('time')}, metadata, parent,"
            . " {$this->dbService->quoteIdentifier('type')}"
            . " FROM {$this->dbService->prefixTable('pages')}"
            . " WHERE tag = ? AND latest = 'Y' LIMIT 1"
            . $lock,
            [$tag]
        );
    }

    /** Drops the core rows of a Content without telling the listeners: reindexing is not a deletion. */
    private function deleteRows(string $tag): void
    {
        $this->dbService->query("DELETE FROM {$this->schema->table()} WHERE tag = ?", [$tag]);
        $this->dbService->query("DELETE FROM {$this->schema->keywordsTable()} WHERE tag = ?", [$tag]);
    }

    /**
     * @param list<IndexedContent> $contents
     */
    private function write(array $contents): void
    {
        $rows = [];
        foreach ($contents as $content) {
            $buckets = $content->buckets === [] ? ['' => ''] : $content->buckets;
            foreach ($buckets as $acl => $text) {
                $rows[] = [
                    $content->tag,
                    $content->lang,
                    (string)$acl,
                    md5((string)$acl),
                    $content->pageReadAcl,
                    $content->owner,
                    $content->contentType,
                    $content->formId,
                    $content->title,
                    (string)$text,
                    $content->updatedAt,
                ];
            }
        }

        if ($rows === []) {
            return;
        }

        $insert = $this->dbService->prepare(
            "INSERT INTO {$this->schema->table()}"
            . ' (tag, lang, acl, acl_hash, page_read_acl, owner, content_type, form_id, title, text, updated_at)'
            . ' VALUES (' . SqlParameters::placeholders(11) . ')'
        );
        foreach ($rows as $row) {
            $insert->execute($row);
        }

        $this->writeKeywords($contents);
    }

    /**
     * The (Content, keyword) rows behind the `tags=` filter.
     *
     * @param list<IndexedContent> $contents
     */
    private function writeKeywords(array $contents): void
    {
        $pairs = [];
        foreach ($contents as $content) {
            foreach ($content->keywords as $keyword) {
                $pairs[$content->tag . "\0" . $keyword] = [$content->tag, $keyword];
            }
        }
        if ($pairs === []) {
            return;
        }

        $insert = $this->dbService->prepare(
            "INSERT INTO {$this->schema->keywordsTable()} (tag, keyword) VALUES ("
            . SqlParameters::placeholders(2) . ')'
        );
        foreach ($pairs as $pair) {
            $insert->execute($pair);
        }
    }
}
