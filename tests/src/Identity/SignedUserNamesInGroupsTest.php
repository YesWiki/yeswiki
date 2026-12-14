<?php

namespace YesWiki\Test\Identity;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Identity\Exception\UserNameDoesNotExistException;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\GroupManager;
use YesWiki\Identity\Service\GroupOperationsService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** An account whose name starts with an ACL sign never widens a group, and an anonymous visitor is never an administrator. */
class SignedUserNamesInGroupsTest extends YesWikiTestCase
{
    private const GROUP = 'SignedUserNamesTestGroup';

    private string $suffix;
    /** @var list<string> */
    private array $tags = [];

    protected function setUp(): void
    {
        $this->suffix = bin2hex(random_bytes(4));
        require_once 'src/migrations/20261214120000_SignedUserNamesLeaveTheGroups.php';
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        $groups = $services->get(GroupManager::class);
        if ($groups->groupExists(self::GROUP)) {
            $groups->delete(self::GROUP);
        }
        $db = $services->get(DbService::class);
        foreach ($this->tags as $tag) {
            $db->query('DELETE FROM ' . $db->prefixTable('pages') . ' WHERE tag = ?', [$tag]);
        }
        parent::tearDown();
    }

    private function account(string $name): string
    {
        $this->getWiki()->services->get(UserManager::class)->create($name, strtolower($name) . '@example.com', bin2hex(random_bytes(12)));
        $this->tags[] = $name;

        return $name;
    }

    private function legacyAccount(string $sign): string
    {
        $name = $this->account('Signed' . ($sign === '+' ? 'Plus' : 'Star') . $this->suffix);
        $db = $this->getWiki()->services->get(DbService::class);
        $db->query('UPDATE ' . $db->prefixTable('pages') . ' SET tag = ? WHERE tag = ?', [$sign . $name, $name]);
        $this->tags[] = $sign . $name;

        return $sign . $name;
    }

    public function testASignedNameCannotBeCreated(): void
    {
        $created = [];
        foreach (['*Helpdesk', '+Support', '%Owner', "Two\nLines"] as $name) {
            try {
                $this->getWiki()->services->get(UserManager::class)->create($name . $this->suffix, strtolower(md5($name)) . $this->suffix . '@example.com', 'password-' . $this->suffix);
                $this->tags[] = $name . $this->suffix;
                $created[] = $name;
            } catch (\Exception) {
            }
        }

        $this->assertSame([], $created);
    }

    public function testASignedAccountCannotBeAddedToAGroup(): void
    {
        $this->expectException(UserNameDoesNotExistException::class);
        $this->getWiki()->services->get(GroupOperationsService::class)->create(self::GROUP, ['+Support' . $this->suffix]);
    }

    public function testTheMigrationTakesSignedAccountsOutOfGroups(): void
    {
        $services = $this->getWiki()->services;
        $plain = $this->account('Plain' . $this->suffix);
        $signed = $this->legacyAccount('*');
        $this->assertNotNull($services->get(UserManager::class)->getOneByName($signed), 'the legacy account must exist for this test to mean anything');
        $groups = $services->get(GroupManager::class);
        $groups->create(self::GROUP, [$plain, $signed, '+']);

        $migration = new \SignedUserNamesLeaveTheGroups();
        $migration->setServices($services);
        $migration->setDbService($services->get(DbService::class));
        $migration->setParams($services->get(ParameterBagInterface::class));
        $migration->run();

        $this->assertSame([$plain, '+'], $groups->getMembers(self::GROUP));
    }

    public function testAnAnonymousVisitorIsNotAnAdministrator(): void
    {
        $this->assertFalse($this->getWiki()->services->get(AclService::class)->isAdmin());
    }
}
