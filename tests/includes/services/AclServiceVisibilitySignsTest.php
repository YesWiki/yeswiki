<?php

namespace YesWiki\Test\Core\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\DbService;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** Checks that page listings read the * and + signs of an ACL list the way AclService::check() does. */
class AclServiceVisibilitySignsTest extends YesWikiTestCase
{
    private const TAG = 'AclVisibilitySignsTestPage';
    private const USER = 'AclVisibilitySignsTestUser';
    private const EMAIL = 'aclvisibilitysigns@example.tld';

    private $previousUser;

    protected function setUp(): void
    {
        $this->previousUser = $_SESSION['user'] ?? null;
        $this->cleanDatabase();
        $services = $this->getWiki()->services;
        if (!$services->get(UserManager::class)->getOneByName(self::USER)) {
            $services->get(UserManager::class)->create(self::USER, self::EMAIL, 'Aa1!aaaaVisibility');
        }
        $services->get(PageManager::class)->save(self::TAG, 'content', '', true);
        $db = $services->get(DbService::class);
        $db->query('UPDATE' . $db->prefixTable('pages') . "SET owner = '' WHERE tag = '" . self::TAG . "'");
    }

    protected function tearDown(): void
    {
        $this->cleanDatabase();
        if ($this->previousUser === null) {
            unset($_SESSION['user']);
        } else {
            $_SESSION['user'] = $this->previousUser;
        }
    }

    public static function lists(): array
    {
        return [
            'star' => ['*', true, true],
            'plus' => ['+', false, true],
            'star after a group' => ["@admins\n*", true, true],
            'star with windows line endings' => ["@admins\r\n * \r\n", true, true],
            'star after a comma' => ['@admins, *', true, true],
            'plus after a comma' => ['@admins,+', false, true],
            'star in a comment' => ["# note * interne\n@admins", false, false],
            'plus in a comment' => ["@admins\n# a + b", false, false],
            'star opening a comment' => ["#*\n@admins", false, false],
            'star after a comma in a comment' => ["@admins\n  # note, * interne", false, false],
            'star inside a name' => ["@admins\nJean*Paul", false, false],
            'star beside a commented refusal' => ["# jamais !*\n*", true, true],
            'refused star' => ['!*', false, false],
        ];
    }

    #[DataProvider('lists')]
    public function testListingsAgreeWithCheck(string $list, bool $anonymous, bool $member): void
    {
        $services = $this->getWiki()->services;
        $db = $services->get(DbService::class);
        $acls = $services->get(AclService::class);
        $db->query('DELETE FROM' . $db->prefixTable('acls') . "WHERE page_tag = '" . self::TAG . "'");
        $db->query('INSERT INTO' . $db->prefixTable('acls') . "SET list = '" . $db->escape($list) . "', page_tag = '" . self::TAG . "', privilege = 'read'");

        unset($_SESSION['user']);
        $this->assertSame($anonymous, $acls->check($list), 'check, anonymous');
        $this->assertSame($anonymous, $this->isListed(), 'listing, anonymous');

        $_SESSION['user'] = ['name' => self::USER, 'lastConnection' => time()];
        $this->assertSame($member, $acls->check($list), 'check, member');
        $this->assertSame($member, $this->isListed(), 'listing, member');
    }

    private function isListed(): bool
    {
        $services = $this->getWiki()->services;
        $db = $services->get(DbService::class);
        $filter = $services->get(AclService::class)->readableFilterSql();
        $this->assertNotSame('', $filter);

        return count($db->loadAll('SELECT tag FROM' . $db->prefixTable('pages') . "WHERE latest = 'Y' AND tag = '" . self::TAG . "'" . $filter . ' /* ' . uniqid() . ' */')) === 1;
    }

    private function cleanDatabase(): void
    {
        $db = $this->getWiki()->services->get(DbService::class);
        $db->query('DELETE FROM' . $db->prefixTable('pages') . "WHERE tag = '" . self::TAG . "'");
        $db->query('DELETE FROM' . $db->prefixTable('acls') . "WHERE page_tag = '" . self::TAG . "'");
    }

    public static function tearDownAfterClass(): void
    {
        $db = (new self('cleanup'))->getWiki()->services->get(DbService::class);
        $db->query('DELETE FROM' . $db->prefixTable('users') . "WHERE email = '" . self::EMAIL . "'");
    }
}
