<?php

namespace YesWiki\Test\Actions;

use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\PageManager;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Render\Service\Performer;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The spam screen takes a content back to an earlier version whole and does nothing without a token. */
class DespamActionTest extends YesWikiTestCase
{
    private const TAG = 'DespamTestPage';

    private PageManager $pages;
    private ?string $actorWas = null;

    protected function setUp(): void
    {
        parent::setUp();
        $services = $this->getWiki()->services;
        $this->actorWas = $services->get(\YesWiki\Identity\Service\AuthenticationService::class)->getLoggedUserName() ?: null;
        self::actAs(self::adminName());
        $this->pages = $services->get(PageManager::class);
        $this->pages->save(self::TAG, [PageBody::CONTENT => 'the good text'], '', true, type: PageType::MENU);
        $this->pages->setMetadata(self::TAG, ['theme' => 'kept']);
        $this->pages->save(self::TAG, [PageBody::CONTENT => 'buy pills'], '', true);
    }

    protected function tearDown(): void
    {
        $request = $this->getWiki()->services->get(CurrentRequest::class)->get();
        $request->request->replace();
        $request->setMethod('GET');
        $this->pages->deleteOrphaned(self::TAG);
        self::actAs($this->actorWas);
        parent::tearDown();
    }

    private function screen(?string $what = null): string
    {
        $request = $this->getWiki()->services->get(CurrentRequest::class)->get();
        if ($what !== null) {
            $request->setMethod('POST');
            $request->request->replace(['spam' => [self::TAG => $what]]);
        }

        return (string)$this->getWiki()->services->get(Performer::class)->run('despam', 'action', []);
    }

    private function goodVersion(): string
    {
        return (string)$this->pages->getRevisions(self::TAG)[1]['id'];
    }

    public function testARecentChangeIsListedWithTheVersionToGoBackTo(): void
    {
        $html = $this->screen();

        $this->assertStringContainsString('name="spam[' . self::TAG . ']"', $html);
        $this->assertStringContainsString('<option value="' . $this->goodVersion() . '">', $html);
    }

    public function testGoingBackKeepsTheTypeAndTheMetadata(): void
    {
        $this->pages->revertToRevision(self::TAG, $this->goodVersion(), true);

        $page = $this->pages->getOne(self::TAG, null, false, true);
        $this->assertNotNull($page);
        $this->assertSame('the good text', PageBody::content($page['body']));
        $this->assertSame(PageType::MENU, $page['type']);
        $this->assertSame('kept', $page['metadatas']['theme'] ?? null);
    }

    public function testNothingChangesWithoutAToken(): void
    {
        $this->screen('delete');

        $page = $this->pages->getOne(self::TAG, null, false, true);
        $this->assertNotNull($page, 'the page is still there');
        $this->assertSame('buy pills', PageBody::content($page['body']));
    }
}
