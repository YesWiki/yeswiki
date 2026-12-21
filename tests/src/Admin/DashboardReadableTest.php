<?php

namespace YesWiki\Test\Admin;

use YesWiki\Admin\Service\DashboardData;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The public dashboard names no Content its reader may not read. */
class DashboardReadableTest extends YesWikiTestCase
{
    private const SECRET = 'DashboardSecretPage';
    private const OPEN = 'DashboardOpenPage';
    private const ORIGIN = 'https://dashboard-readable.example';

    protected function setUp(): void
    {
        parent::setUp();
        $services = $this->getWiki()->services;
        $services->get(AuthenticationService::class)->logout();
        foreach ([self::SECRET => '@admins', self::OPEN => '*'] as $tag => $readers) {
            $services->get(PageManager::class)->save($tag, ['title' => $tag, 'content' => 'x'], '', true);
            $services->get(AclService::class)->save($tag, 'read', $readers);
            $services->get(TripleStore::class)->create($tag, TripleStore::SOURCE_URL_URI, self::ORIGIN . '/?' . $tag, '', '');
        }
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        foreach ([self::SECRET, self::OPEN] as $tag) {
            $services->get(TripleStore::class)->delete($tag, TripleStore::SOURCE_URL_URI, null, '', '');
            $services->get(PageManager::class)->deleteOrphaned($tag);
        }
        parent::tearDown();
    }

    public function testAVisitorSeesOnlyReadableContent(): void
    {
        $data = $this->getWiki()->services->get(DashboardData::class);
        $indexed = array_column(array_merge(...array_values($data->pageIndex()['letters'])), 'tag');
        $sources = array_column(DashboardData::byOrigin($data->imported()), 'entries', 'origin');

        $this->assertContains(self::OPEN, $indexed);
        $this->assertNotContains(self::SECRET, $indexed);
        $this->assertSame([self::OPEN], array_column($sources[self::ORIGIN], 'tag'));
    }
}
