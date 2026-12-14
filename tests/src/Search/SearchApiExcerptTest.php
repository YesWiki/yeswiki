<?php

namespace YesWiki\Test\Search;

use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PageManager;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\Queue\QueueSchema;
use YesWiki\Search\Api\SearchApiController;
use YesWiki\Search\Entity\SearchEngine;
use YesWiki\Search\Entity\SearchHit;
use YesWiki\Search\Entity\SearchRequest;
use YesWiki\Search\Entity\SearchResults;
use YesWiki\Search\Message\ReindexContent;
use YesWiki\Search\Service\SearchEngineSelector;
use YesWiki\Search\Service\SearchIndexer;
use YesWiki\Search\Service\SearchIndexSchema;
use YesWiki\Search\Service\SqlSearchEngine;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** An engine that answers with the hits it is given, one excerpt of its own and one left to the presenter. */
class ExcerptFakeEngine implements SearchEngine
{
    /** @param list<SearchHit> $hits */
    public function __construct(private readonly array $hits)
    {
    }

    public function name(): string
    {
        return 'excerpts';
    }

    public function isReady(): bool
    {
        return true;
    }

    public function search(SearchRequest $request): SearchResults
    {
        return new SearchResults($this->hits, count($this->hits), false);
    }

    public function facets(string $phrase): array
    {
        return [];
    }

    public function formFacets(string $phrase): array
    {
        return [];
    }
}

/** /api/search shows an engine's excerpt as it comes and escapes the one it builds from the SQL index. */
class SearchApiExcerptTest extends YesWikiTestCase
{
    private const TAG = 'SearchApiExcerptTestPage';
    private const ENGINE_TAG = 'SearchApiExcerptTestEngineOnly';
    private const ENGINE_EXCERPT = 'un <mark>pommier</mark> &amp; une &lt;poire&gt;';

    /** @var array{bool, mixed}|null */
    private ?array $selectorWas = null;

    private int $queueWas = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->getWiki()->services->get(SearchIndexSchema::class)->exists()) {
            $this->markTestSkipped('no search index on this wiki -- run ./yeswicli migrate');
        }
        $services = $this->getWiki()->services;
        $this->queueWas = (int)$services->get(DbService::class)->scalar('SELECT MAX(id) FROM ' . $services->get(QueueSchema::class)->table(), 0);
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        if ($this->selectorWas !== null) {
            $table = new \ReflectionProperty(Container::class, 'services');
            $built = $table->getValue($services);
            unset($built[SearchEngineSelector::class]);
            if ($this->selectorWas[0]) {
                $built[SearchEngineSelector::class] = $this->selectorWas[1];
            }
            $table->setValue($services, $built);
            $this->selectorWas = null;
        }
        $services->get(PageManager::class)->deleteOrphaned(self::TAG);
        $services->get(SearchIndexer::class)->delete(self::TAG);
        $services->get(DbService::class)->query(
            "DELETE FROM {$services->get(QueueSchema::class)->table()} WHERE id > ? AND message_type = ? AND dedup_key = ?",
            [$this->queueWas, ReindexContent::class, ReindexContent::UNIQUE_KEY_PREFIX . self::TAG]
        );
        parent::tearDown();
    }

    public function testTheEnginesExcerptPassesThroughAndTheIndexsIsEscaped(): void
    {
        $services = $this->getWiki()->services;
        $services->get(PageManager::class)->deleteOrphaned(self::TAG);
        $services->get(PageManager::class)->save(self::TAG, [
            PageBody::TITLE => 'Excerpt pommier',
            PageBody::CONTENT => 'un pommier penché & "fleuri", pommes < poires',
        ], '', true);
        $services->get(SearchIndexer::class)->index(self::TAG);
        $this->useEngine(new ExcerptFakeEngine([
            new SearchHit(self::ENGINE_TAG, 'Engine pommier', 'page', '', '2026-11-19 10:00:00', self::ENGINE_EXCERPT),
            new SearchHit(self::TAG, 'Excerpt pommier', 'page', '', '2026-11-19 10:00:00'),
        ]));

        $html = (string)$services->get(SearchApiController::class)
            ->search(Request::create('/api/search', 'GET', ['q' => 'pommier', 'facets' => '0']))
            ->getContent();

        $this->assertStringContainsString(self::ENGINE_EXCERPT, $html, "the engine's excerpt, unchanged");
        $this->assertStringContainsString('penché &amp; &quot;fleuri&quot;, pommes &lt; poires', $html, "the index's excerpt, escaped");
        $this->assertStringNotContainsString('pommes < poires', $html);
    }

    private function useEngine(SearchEngine $engine): void
    {
        $services = $this->getWiki()->services;
        $table = new \ReflectionProperty(Container::class, 'services');
        $built = $table->getValue($services);
        $this->selectorWas = [array_key_exists(SearchEngineSelector::class, $built), $built[SearchEngineSelector::class] ?? null];
        $sql = $services->get(SqlSearchEngine::class);
        $built[SearchEngineSelector::class] = new SearchEngineSelector([$engine, $sql], $sql, new NullLogger());
        $table->setValue($services, $built);
    }
}
