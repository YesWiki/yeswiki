<?php

namespace YesWiki\Test\Core\Service;

use YesWiki\Core\Service\DeletionRedirect;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** After a deletion the visitor goes back where they came from, never to the page that was just deleted. */
class DeletionRedirectTest extends YesWikiTestCase
{
    private const DELETED = 'DeletionRedirectEvent';

    private $wiki;
    private DeletionRedirect $redirect;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $this->redirect = $this->wiki->services->get(DeletionRedirect::class);
    }

    public function testAnEntryDeletedInsideACalendarIframeReloadsTheCalendar()
    {
        $this->assertSame(DeletionRedirect::RELOAD_PARENT, $this->after($this->url('iframe', self::DELETED)));
    }

    public function testAnEntryDeletedFromItsOwnPageGoesToTheHomePage()
    {
        $this->assertSame($this->home(), $this->after($this->url('', self::DELETED)));
        $this->assertSame($this->home(), $this->after($this->url('', self::DELETED) . '&foo=bar'));
    }

    public function testTheDeletedPageIsRecognisedWhateverTheSchemeAndCase()
    {
        $url = preg_replace('#^https?://#', 'http://', $this->url('', strtolower(self::DELETED)));

        $this->assertSame($this->home(), $this->after($url));
    }

    public function testAnotherPageIsWhereTheVisitorGoesBack()
    {
        foreach ([$this->url('', 'CalendrierCA'), $this->url('iframe', 'CalendrierCA'), $this->url('', self::DELETED . 'Bis')] as $url) {
            $this->assertSame($url, $this->after($url));
        }
    }

    public function testABazarPageLosesTheEntryItWasShowing()
    {
        $page = $this->url('', 'BazaR') . '&vue=consulter';

        $this->assertSame($page, $this->after($page . '&action=voir_fiche&id_fiche=' . self::DELETED));
    }

    public function testNoIncomingUrlGoesToTheHomePage()
    {
        $this->assertSame($this->home(), $this->after(''));
    }

    private function after(string $incomingUrl): string
    {
        return $this->redirect->after(self::DELETED, $incomingUrl);
    }

    private function url(string $handler, string $tag): string
    {
        return $this->wiki->href($handler, $tag, null, false);
    }

    private function home(): string
    {
        return $this->url('', $this->wiki->config['root_page']);
    }
}
