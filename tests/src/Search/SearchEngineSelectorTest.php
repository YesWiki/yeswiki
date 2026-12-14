<?php

namespace YesWiki\Test\Search;

use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PageManager;
use YesWiki\Search\Api\SearchApiController;
use YesWiki\Search\Entity\SearchEngine;
use YesWiki\Search\Entity\SearchRequest;
use YesWiki\Search\Entity\SearchResults;
use YesWiki\Search\Service\SearchEngineSelector;
use YesWiki\Search\Service\SearchIndexer;
use YesWiki\Search\Service\SearchIndexSchema;
use YesWiki\Search\Service\SqlSearchEngine;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A scripted engine: ready or not, and optionally failing every question. */
class SelectorFakeEngine implements SearchEngine
{
    public function __construct(
        private readonly string $name,
        public bool $ready = true,
        private readonly bool $throws = false,
        private readonly bool $readinessThrows = false,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function isReady(): bool
    {
        if ($this->readinessThrows) {
            throw new \RuntimeException('index unreachable');
        }

        return $this->ready;
    }

    public function search(SearchRequest $request): SearchResults
    {
        if ($this->throws) {
            throw new \RuntimeException('engine down');
        }

        return SearchResults::none();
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

/** The selector picks the first ready extension engine and falls back to the SQL index. */
class SearchEngineSelectorTest extends YesWikiTestCase
{
    private const TAG = 'SearchEngineSelectorTestPage';

    /** @param list<SearchEngine> $engines */
    private function selector(array $engines): SearchEngineSelector
    {
        $sql = $this->getWiki()->services->get(SqlSearchEngine::class);

        return new SearchEngineSelector([...$engines, $sql], $sql, new NullLogger());
    }

    public function testWithoutAReadyEngineTheSqlIndexAnswers(): void
    {
        $this->assertSame('sql', $this->selector([new SelectorFakeEngine('loupe', ready: false)])->current()->name());
    }

    public function testAReadyExtensionEngineAnswers(): void
    {
        $this->assertSame('loupe', $this->selector([new SelectorFakeEngine('loupe', ready: true)])->current()->name());
    }

    public function testAThrowingEngineFallsBackForTheWholeRequest(): void
    {
        $seen = [];
        $selector = $this->selector([new SelectorFakeEngine('loupe', ready: true, throws: true)]);
        $selector->answer(function (SearchEngine $e) use (&$seen) {
            $seen[] = $e->name();

            return $e->search(new SearchRequest('x'));
        });
        $this->assertSame(['loupe', 'sql'], $seen);
        $this->assertSame('sql', $selector->current()->name());
    }

    public function testAnEngineWhoseReadinessCheckThrowsStepsAside(): void
    {
        $seen = [];
        $selector = $this->selector([new SelectorFakeEngine('loupe', readinessThrows: true)]);
        $this->assertSame('sql', $selector->current()->name());
        $selector->answer(function (SearchEngine $e) use (&$seen) {
            $seen[] = $e->name();

            return $e->search(new SearchRequest('x'));
        });
        $this->assertSame(['sql'], $seen);
    }

    public function testTheSqlEngineIsNotCountedAsProvided(): void
    {
        $this->assertSame(['loupe'], $this->selector([new SelectorFakeEngine('loupe', ready: false)])->provided());
    }

    public function testTheChoiceIsForgottenBetweenRequests(): void
    {
        $loupe = new SelectorFakeEngine('loupe', ready: false);
        $selector = $this->selector([$loupe]);
        $this->assertSame('sql', $selector->current()->name());
        $loupe->ready = true;
        $this->assertSame('sql', $selector->current()->name(), 'the choice is memoised within a request');
        $selector->startNewRequest();
        $this->assertSame('loupe', $selector->current()->name());
    }

    public function testTheApiStillAnswersThroughTheSelector(): void
    {
        if (!$this->getWiki()->services->get(SearchIndexSchema::class)->exists()) {
            $this->markTestSkipped('no search index on this wiki -- run ./yeswicli migrate');
        }
        $wiki = $this->getWiki();
        $wiki->services->get(PageManager::class)->deleteOrphaned(self::TAG);
        $wiki->services->get(PageManager::class)->save(self::TAG, [
            PageBody::TITLE => 'Selecteur pommier',
            PageBody::CONTENT => 'un texte sur le pommier du selecteur',
        ], '', true);
        $wiki->services->get(SearchIndexer::class)->index(self::TAG);
        try {
            $response = $wiki->services->get(SearchApiController::class)
                ->search(Request::create('/api/search', 'GET', ['q' => 'pommier']));
            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringContainsString(self::TAG, (string)$response->getContent());
            $this->assertStringContainsString('Selecteur pommier', (string)$response->getContent());
        } finally {
            $wiki->services->get(PageManager::class)->deleteOrphaned(self::TAG);
            $wiki->services->get(SearchIndexer::class)->delete(self::TAG);
        }
    }
}
