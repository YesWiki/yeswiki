<?php

namespace YesWiki\Test\Content;

use YesWiki\Content\Handler\DeletepageHandler;
use YesWiki\Content\Service\DeletionRedirect;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** After a deletion the visitor goes back where they came from, never to the page that was just deleted. */
class DeletionRedirectTest extends YesWikiTestCase
{
    private const DELETED = 'DeletionRedirectEvent';

    private DeletionRedirect $redirect;
    private UrlFormatter $urls;

    protected function setUp(): void
    {
        parent::setUp();
        $services = $this->getWiki()->services;
        $this->redirect = $services->get(DeletionRedirect::class);
        $this->urls = $services->get(UrlFormatter::class);
    }

    public function testAnEntryDeletedInsideACalendarIframeReloadsTheCalendar(): void
    {
        $this->assertSame(DeletionRedirect::RELOAD_PARENT, $this->after($this->url('iframe', self::DELETED)));
    }

    public function testAnEntryDeletedFromItsOwnPageGoesToTheHomePage(): void
    {
        $this->assertSame($this->redirect->homeUrl(), $this->after($this->url('', self::DELETED)));
        $this->assertSame($this->redirect->homeUrl(), $this->after($this->url('', self::DELETED) . '&foo=bar'));
    }

    public function testTheDeletedPageIsRecognisedWhateverTheSchemeAndCase(): void
    {
        $url = (string)preg_replace('#^https?://#', 'http://', $this->url('', strtolower(self::DELETED)));

        $this->assertSame($this->redirect->homeUrl(), $this->after($url));
    }

    public function testAnotherPageIsWhereTheVisitorGoesBack(): void
    {
        foreach ([$this->url('', 'CalendrierCA'), $this->url('iframe', 'CalendrierCA'), $this->url('', self::DELETED . 'Bis')] as $url) {
            $this->assertSame($url, $this->after($url));
        }
    }

    public function testABazarPageLosesTheEntryItWasShowing(): void
    {
        $page = $this->url('', 'BazaR') . '&vue=consulter';

        $this->assertSame($page, $this->after($page . '&action=voir_fiche&tag=' . self::DELETED));
    }

    public function testNoIncomingUrlGoesToTheHomePage(): void
    {
        $this->assertSame($this->redirect->homeUrl(), $this->after(''));
    }

    public function testTheReloadPageCannotBeBrokenOutOfByItsUrls(): void
    {
        $page = DeletepageHandler::reloadParentPage('https://x.test/?A</script><b>', 'https://x.test/?A/iframe');

        $this->assertStringNotContainsString('</script><b>', $page);
        $this->assertStringContainsString('window.parent.location.reload()', $page);
    }

    private function after(string $incomingUrl): string
    {
        return $this->redirect->after(self::DELETED, $incomingUrl);
    }

    private function url(string $handler, string $tag): string
    {
        return $this->urls->href($handler, $tag, null, false);
    }
}
