<?php

namespace YesWiki\Test\Bazar\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Core\Controller\PageController;
use YesWiki\Core\Service\DbService;
use YesWiki\Core\Service\GroupManager;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\Service\TripleStore;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** An admin deletes an entry the bazar cannot read: an empty body, or a form that no longer exists. */
class EntryManagerDeleteUnreadableTest extends YesWikiTestCase
{
    private const TAG = 'EntryManagerDeleteUnreadable';

    private $wiki;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $_SESSION['user'] = ['name' => $this->wiki->services->get(GroupManager::class)->getMembers('admins')[0]];
        $this->wiki->services->get(PageManager::class)->deleteOrphaned(self::TAG);
    }

    protected function tearDown(): void
    {
        $this->wiki->services->get(PageManager::class)->deleteOrphaned(self::TAG);
        unset($_SESSION['user']);
    }

    public static function unreadableBodies(): array
    {
        return [
            'empty body' => [''],
            'form gone' => [json_encode(['id_typeannonce' => '987654', 'id_fiche' => self::TAG, 'bf_titre' => 'Orphan'])],
        ];
    }

    #[DataProvider('unreadableBodies')]
    public function testAnAdminDeletesIt(string $body)
    {
        $this->insertEntryRow($body);

        $this->assertTrue($this->wiki->services->get(PageController::class)->delete(self::TAG));

        $db = $this->wiki->services->get(DbService::class);
        $this->assertEmpty($db->loadAll("SELECT id FROM {$db->prefixTable('pages')} WHERE tag = '" . self::TAG . "'"));
        $this->assertFalse($this->wiki->services->get(EntryManager::class)->isEntry(self::TAG));
    }

    public function testATagWithNoPageIsStillRefused()
    {
        $this->wiki->services->get(TripleStore::class)->create(self::TAG, TripleStore::TYPE_URI, EntryManager::TRIPLES_ENTRY_ID, '', '');

        $this->expectExceptionMessage('Not existing entry');
        $this->wiki->services->get(EntryManager::class)->delete(self::TAG);
    }

    private function insertEntryRow(string $body): void
    {
        $db = $this->wiki->services->get(DbService::class);
        $db->query("INSERT INTO {$db->prefixTable('pages')} (tag, time, body, body_r, owner, user, latest, comment_on)"
            . " VALUES ('" . self::TAG . "', '2026-04-20 19:21:24', '" . $db->escape($body) . "', '', 'WikiAdmin', '74.7.243.212', 'Y', '')");
        $this->wiki->services->get(TripleStore::class)->create(self::TAG, TripleStore::TYPE_URI, EntryManager::TRIPLES_ENTRY_ID, '', '');
    }
}
