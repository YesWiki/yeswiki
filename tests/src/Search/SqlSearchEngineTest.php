<?php

namespace YesWiki\Test\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Search\Entity\SearchEngine;
use YesWiki\Search\Entity\SearchHit;
use YesWiki\Search\Entity\SearchRequest;
use YesWiki\Search\Service\SearchIndexer;
use YesWiki\Search\Service\SearchIndexQuery;
use YesWiki\Search\Service\SearchIndexSchema;
use YesWiki\Search\Service\SqlSearchEngine;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The SQL index answers through the SearchEngine contract exactly as SearchIndexQuery does. */
class SqlSearchEngineTest extends YesWikiTestCase
{
    private const TAGS = ['SqlSearchEngineFixture1', 'SqlSearchEngineFixture2', 'SqlSearchEngineFixture3'];
    private const TITLES = ['Sqlquiproquo citron', 'Sqlquiproquo abricot', 'Sqlquiproquo mirabelle'];
    private const CONTENTS = [
        'une sqlquiproquo de tomates et de mirabelles du clos',
        'une sqlquiproquo de carottes du potager',
        'une sqlquiproquo de mirabelles confites, rien d\'autre',
    ];

    private static ?string $formId = null;
    private static ?string $entryTag = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->getWiki()->services->get(SearchIndexSchema::class)->exists()) {
            $this->markTestSkipped('no search index on this wiki -- run ./yeswicli migrate');
        }
    }

    /** Built once: the pages are saved a second apart so that every date sort has an order to show. */
    public static function setUpBeforeClass(): void
    {
        $wiki = self::getWiki();
        if (!$wiki->services->get(SearchIndexSchema::class)->exists()) {
            return;
        }
        self::removeFixtures();
        foreach (self::TAGS as $i => $tag) {
            if ($i > 0) {
                sleep(1);
            }
            $wiki->services->get(PageManager::class)->save($tag, [
                PageBody::TITLE => self::TITLES[$i],
                PageBody::CONTENT => self::CONTENTS[$i],
                PageBody::KEYWORDS => $i === 0 ? ['sqlpommeraie'] : [],
            ], '', true);
            $wiki->services->get(SearchIndexer::class)->index($tag);
        }

        $formManager = $wiki->services->get(FormManager::class);
        $id = 9400;
        while ($formManager->getOne((string)$id) !== null) {
            $id++;
        }
        self::$formId = (string)$id;
        $formManager->create([
            'id' => self::$formId,
            'label' => 'Sql search engine parity form',
            'description' => '',
            'template' => [
                ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre'],
                ['type' => 'tags', 'name' => 'bf_motscles', 'label' => 'Mots cles'],
            ],
        ]);
        sleep(1);
        $entry = $wiki->services->get(EntryManager::class)->create(self::$formId, [
            'form_id' => self::$formId,
            'antispam' => 1,
            'bf_titre' => 'Sqlquiproquo fiche',
            'bf_motscles' => 'sqlpommeraie',
        ]);
        self::$entryTag = (string)($entry['tag'] ?? '');
        self::reindexWaitingContents($wiki);
    }

    public static function tearDownAfterClass(): void
    {
        self::removeFixtures();
    }

    private static function removeFixtures(): void
    {
        $wiki = self::getWiki();
        if (self::$entryTag !== null && self::$entryTag !== '') {
            try {
                $wiki->services->get(EntryManager::class)->delete(self::$entryTag);
            } catch (\Throwable $ignored) {
            }
            $wiki->services->get(SearchIndexer::class)->delete(self::$entryTag);
            self::$entryTag = null;
        }
        if (self::$formId !== null) {
            try {
                $wiki->services->get(FormManager::class)->delete(self::$formId);
            } catch (\Throwable $ignored) {
            }
            self::$formId = null;
        }
        foreach (self::TAGS as $tag) {
            $wiki->services->get(PageManager::class)->deleteOrphaned($tag);
            $wiki->services->get(SearchIndexer::class)->delete($tag);
        }
    }

    private function query(): SearchIndexQuery
    {
        return $this->getWiki()->services->get(SearchIndexQuery::class);
    }

    private function engine(): SqlSearchEngine
    {
        return $this->getWiki()->services->get(SqlSearchEngine::class);
    }

    private const FIXTURE_FORM = '@fixture-form';

    /**
     * The request, and whether it must find something.
     *
     * @return iterable<string, array{SearchRequest, bool}>
     */
    public static function requests(): iterable
    {
        yield 'phrase' => [new SearchRequest('sqlquiproquo'), true];
        yield 'two words' => [new SearchRequest('sqlquiproquo mirabelle'), true];
        yield 'nothing found' => [new SearchRequest('zzzintrouvablezzz'), false];
        yield 'empty phrase' => [new SearchRequest(''), true];
        yield 'empty phrase, a type' => [new SearchRequest('', contentType: 'entry'), true];
        yield 'phrase and type' => [new SearchRequest('sqlquiproquo', contentType: 'entry'), true];
        yield 'form' => [new SearchRequest('sqlquiproquo', contentType: 'entry', formId: self::FIXTURE_FORM), true];
        yield 'empty phrase, a form' => [new SearchRequest('', formId: self::FIXTURE_FORM), true];
        yield 'tags only' => [new SearchRequest('', tags: ['sqlpommeraie']), true];
        yield 'phrase and tags' => [new SearchRequest('sqlquiproquo', tags: ['sqlpommeraie']), true];
        yield 'tag nobody carries' => [new SearchRequest('sqlquiproquo', tags: ['absent']), false];
        foreach (array_keys(SearchIndexQuery::SORTS) as $sort) {
            yield 'sorted by ' . $sort => [new SearchRequest('sqlquiproquo', sort: $sort), true];
        }
        yield 'limit' => [new SearchRequest('sqlquiproquo', limit: 2), true];
        yield 'offset' => [new SearchRequest('sqlquiproquo', limit: 2, offset: 2), true];
        yield 'offset past the end' => [new SearchRequest('sqlquiproquo', offset: 40), false];
    }

    #[DataProvider('requests')]
    public function testItAnswersWhatTheIndexQueryAnswers(SearchRequest $request, bool $matches): void
    {
        if ($request->formId === self::FIXTURE_FORM) {
            $request = new SearchRequest($request->phrase, $request->contentType, (string)self::$formId, $request->tags, $request->sort, $request->limit, $request->offset);
        }
        if ($request->phrase === '' && $request->tags === []) {
            $expected = $this->query()->all($request->contentType, $request->limit, $request->offset, [], $request->sort, $request->formId);
        } else {
            $expected = $this->query()->search($request->phrase, $request->contentType, $request->limit, $request->offset, $request->tags, $request->sort, $request->formId);
        }
        if ($matches) {
            $this->assertNotSame([], $expected['results'], 'the case is meant to match something');
        }
        $actual = $this->engine()->search($request);
        $this->assertSame($expected['results'], array_map(fn (SearchHit $h) => $h->toRow(), $actual->hits));
        $this->assertSame([$expected['total'], $expected['capped']], [$actual->total, $actual->capped]);
    }

    /** Without this, every sort could be the default order and still agree with itself. */
    public function testTheSortsReallyOrderTheFixtures(): void
    {
        $order = fn (string $sort): array => array_map(
            fn (SearchHit $h) => $h->tag,
            $this->engine()->search(new SearchRequest('sqlquiproquo', sort: $sort))->hits
        );
        $this->assertSame(array_reverse($order('title:asc')), $order('title:desc'));
        $this->assertSame(array_reverse($order('updated_at:asc')), $order('updated_at:desc'));
        $this->assertSame(array_reverse($order('created_at:asc')), $order('created_at:desc'));
        $this->assertNotSame($order('title:asc'), $order('title:desc'));
        $this->assertNotSame($order('created_at:asc'), $order('created_at:desc'));
    }

    public function testTheFixturesAreFound(): void
    {
        $this->assertSame(4, $this->engine()->search(new SearchRequest('sqlquiproquo'))->total);
    }

    public function testFacetsAreTheIndexQueryFacets(): void
    {
        $this->assertSame($this->query()->facets('sqlquiproquo'), $this->engine()->facets('sqlquiproquo'));
    }

    public function testFormFacetsAreTheIndexQueryFormFacets(): void
    {
        $this->assertSame($this->query()->formFacets('sqlquiproquo'), $this->engine()->formFacets('sqlquiproquo'));
    }

    public function testItIsTheSqlEngineAndIsReady(): void
    {
        $this->assertInstanceOf(SearchEngine::class, $this->engine());
        $this->assertSame('sql', $this->engine()->name());
        $this->assertTrue($this->engine()->isReady());
    }
}
