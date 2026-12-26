<?php

namespace YesWiki\Test\Search;

use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\AbstractLogger;
use YesWiki\Content\Service\PageManager;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\Queue\QueueStatistics;
use YesWiki\Search\Entity\IndexesContent;
use YesWiki\Search\Service\SearchableTextExtractor;
use YesWiki\Search\Service\SearchIndexer;
use YesWiki\Search\Service\SearchIndexSchema;
use YesWiki\Test\Core\YesWikiTestCase;
use YesWiki\Test\Kernel\QueueTestKit;

require_once 'tests/YesWikiTestCase.php';
require_once 'tests/src/Kernel/QueueTestKit.php';

/** The core index tells the listeners what it wrote, and a listener never breaks the core. */
#[CoversClass(SearchIndexer::class)]
class IndexesContentTest extends YesWikiTestCase
{
    private const PREFIX = 'IndexesContent';
    private const TAG = 'IndexesContentFixture';

    private QueueTestKit $kit;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->getWiki()->services->get(SearchIndexSchema::class)->exists()) {
            $this->markTestSkipped('no search index on this wiki -- run ./yeswicli migrate');
        }
        $this->kit = new QueueTestKit();
    }

    protected function tearDown(): void
    {
        $this->kit->dispose();
        $services = $this->getWiki()->services;
        if ($services->get(SearchIndexSchema::class)->exists()) {
            $db = $services->get(DbService::class);
            foreach ($db->loadAll("SELECT DISTINCT tag FROM {$db->prefixTable('pages')} WHERE tag LIKE ?", [self::PREFIX . '%']) as $row) {
                $services->get(PageManager::class)->deleteOrphaned((string)$row['tag']);
            }
            $db->query("DELETE FROM {$services->get(SearchIndexSchema::class)->table()} WHERE tag LIKE ?", [self::PREFIX . '%']);
            $db->query("DELETE FROM {$services->get(SearchIndexSchema::class)->keywordsTable()} WHERE tag LIKE ?", [self::PREFIX . '%']);
        }
        parent::tearDown();
    }

    public function testIndexingNotifiesOnceWithTheRowAndTheContents(): void
    {
        $this->savePage(self::TAG);
        $spy = new IndexesContentSpy();

        $this->indexer([$spy])->index(self::TAG);

        $this->assertSame([['indexed', self::TAG, true, 1]], $spy->calls);
    }

    public function testIndexingAGoneContentNotifiesWithNoRow(): void
    {
        $spy = new IndexesContentSpy();

        $this->indexer([$spy])->index('IndexesContentGone');

        $this->assertSame([['indexed', 'IndexesContentGone', false, 0]], $spy->calls);
    }

    public function testReindexingDoesNotReportADeletion(): void
    {
        $this->savePage(self::TAG);
        $spy = new IndexesContentSpy();
        $indexer = $this->indexer([$spy]);

        $indexer->index(self::TAG);
        $indexer->index('IndexesContentGone');

        $this->assertNotContains('deleted', array_column($spy->calls, 0));
    }

    public function testDeletingNotifiesTheTag(): void
    {
        $spy = new IndexesContentSpy();

        $this->indexer([$spy])->delete(self::TAG);

        $this->assertSame([['deleted', self::TAG]], $spy->calls);
    }

    public function testAThrowingListenerDoesNotFailADelete(): void
    {
        $this->savePage(self::TAG);
        $spy = new IndexesContentSpy();
        $spy->throwOn = 'deleted';
        $after = new IndexesContentSpy();
        $indexer = $this->indexer([$spy, $after]);
        $indexer->index(self::TAG);
        $this->assertGreaterThan(0, $this->rowsFor(self::TAG));

        $indexer->delete(self::TAG);

        $this->assertSame(0, $this->rowsFor(self::TAG));
        $this->assertContains(['deleted', self::TAG], $after->calls, 'the other listeners still hear of it');
    }

    public function testAThrowingListenerWithNoLoggerDoesNotFailARename(): void
    {
        $spy = new IndexesContentSpy();
        $spy->throwOn = 'renamed';

        $this->indexer([$spy], null)->rename('IndexesContentOld', 'IndexesContentNew');

        $this->addToAssertionCount(1);
    }

    public function testAThrowingListenerIsLogged(): void
    {
        $spy = new IndexesContentSpy();
        $spy->throwOn = 'deleted';
        $logger = new class () extends AbstractLogger {
            /** @var list<array{mixed, string, array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message, $context];
            }
        };

        $this->indexer([$spy], $logger)->delete(self::TAG);

        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0][0]);
        $this->assertStringContainsString(IndexesContentSpy::class, $logger->records[0][1]);
        $this->assertStringContainsString(self::TAG, $logger->records[0][1]);
    }

    public function testAThrowingListenerFailsTheIndexingAfterTheCoreRowsAreWritten(): void
    {
        $this->savePage(self::TAG);
        $spy = new IndexesContentSpy();
        $spy->throwOn = 'indexed';

        $this->expectException(\RuntimeException::class);
        try {
            $this->indexer([$spy])->index(self::TAG);
        } finally {
            $this->assertGreaterThan(0, $this->rowsFor(self::TAG));
        }
    }

    public function testRenamingNotifiesTheOldAndNewTags(): void
    {
        $spy = new IndexesContentSpy();

        $this->indexer([$spy])->rename('IndexesContentOld', 'IndexesContentNew');

        $this->assertSame([['renamed', 'IndexesContentOld', 'IndexesContentNew']], $spy->renames);
    }

    public function testLatestRowIsTheRawPagesRowOrNull(): void
    {
        $this->savePage(self::TAG);
        $indexer = $this->indexer([]);

        $row = $indexer->latestRow(self::TAG);

        $this->assertNotNull($row);
        $this->assertSame(self::TAG, $row['tag']);
        $this->assertArrayHasKey('body', $row);
        $this->assertNull($indexer->latestRow('IndexesContentGone'));
    }

    private function savePage(string $tag): void
    {
        $this->getWiki()->services->get(PageManager::class)->save($tag, ['title' => 'Fixture', 'content' => 'some indexescontentword text'], '', true);
    }

    private function rowsFor(string $tag): int
    {
        $services = $this->getWiki()->services;

        return (int)$services->get(DbService::class)->scalar(
            "SELECT COUNT(*) FROM {$services->get(SearchIndexSchema::class)->table()} WHERE tag = ?",
            0,
            [$tag]
        );
    }

    /** @param list<IndexesContent> $listeners */
    private function indexer(array $listeners, ?\Psr\Log\LoggerInterface $logger = null): SearchIndexer
    {
        $services = $this->getWiki()->services;

        return new SearchIndexer(
            $services->get(DbService::class),
            $services->get(SearchIndexSchema::class),
            $services->get(SearchableTextExtractor::class),
            $this->kit->bus,
            $services->get(QueueStatistics::class),
            $listeners,
            $logger
        );
    }
}

class IndexesContentSpy implements IndexesContent
{
    /** @var list<array<int, mixed>> */
    public array $calls = [];
    /** @var list<array<int, string>> */
    public array $renames = [];
    public ?string $throwOn = null;

    public function indexed(string $tag, ?array $row, array $contents): void
    {
        $this->calls[] = ['indexed', $tag, $row !== null, count($contents)];
        $this->maybeThrow('indexed');
    }

    public function deleted(string $tag): void
    {
        $this->calls[] = ['deleted', $tag];
        $this->maybeThrow('deleted');
    }

    public function renamed(string $oldTag, string $newTag): void
    {
        $this->renames[] = ['renamed', $oldTag, $newTag];
        $this->maybeThrow('renamed');
    }

    private function maybeThrow(string $method): void
    {
        if ($this->throwOn === $method) {
            throw new \RuntimeException("spy fails on {$method}");
        }
    }
}
