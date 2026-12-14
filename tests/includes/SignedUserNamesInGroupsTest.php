<?php

namespace YesWiki\Test\Core;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Core\Controller\GroupController;
use YesWiki\Core\Exception\UserNameDoesNotExistException;
use YesWiki\Core\Service\DbService;
use YesWiki\Core\Service\GroupManager;
use YesWiki\Core\Service\UserManager;

require_once 'tests/YesWikiTestCase.php';

/** An account whose name starts with an ACL sign never widens a group, and an anonymous visitor is never an administrator. */
class SignedUserNamesInGroupsTest extends YesWikiTestCase
{
    private const GROUP = 'SignedUserNamesTestGroup';

    private array $users = [];

    protected function setUp(): void
    {
        $GLOBALS['wiki'] = $this->getWiki();
        require_once 'includes/migrations/20261214000000_RemoveSignedUserNamesFromGroups.php';
    }

    protected function tearDown(): void
    {
        $wiki = $this->getWiki();
        $groupManager = $wiki->services->get(GroupManager::class);
        if ($groupManager->groupExists(self::GROUP)) {
            $groupManager->delete(self::GROUP);
        }
        $userManager = $wiki->services->get(UserManager::class);
        foreach ($this->users as $name) {
            if ($user = $userManager->getOneByName($name)) {
                $userManager->delete($user);
            }
        }
        unset($_SESSION['user']);
    }

    private function legacyAccount(string $name): string
    {
        $this->getWiki()->services->get(UserManager::class)->create($name, strtolower(md5($name)) . '@example.com', 'password-' . $name);
        $this->users[] = $name;

        return $name;
    }

    public function testASignedAccountCannotBeAddedToAGroup()
    {
        $name = $this->legacyAccount('+SignedTest' . random_int(1000, 9999));

        $this->expectException(UserNameDoesNotExistException::class);
        $this->getWiki()->services->get(GroupController::class)->create(self::GROUP, [$name]);
    }

    public function testTheMigrationTakesSignedAccountsOutOfGroups()
    {
        $wiki = $this->getWiki();
        $plain = $this->legacyAccount('PlainTest' . random_int(1000, 9999));
        $signed = $this->legacyAccount('*SignedTest' . random_int(1000, 9999));
        $groupManager = $wiki->services->get(GroupManager::class);
        $groupManager->create(self::GROUP, [$plain, $signed, '+']);
        $this->assertTrue($wiki->services->get(UserManager::class)->isInGroup(self::GROUP, 'SomebodyElse', false));

        $migration = new \RemoveSignedUserNamesFromGroups();
        $migration->setWiki($wiki);
        $migration->setDbService($wiki->services->get(DbService::class));
        $migration->setParams($wiki->services->get(ParameterBagInterface::class));
        $migration->run();

        $this->assertSame([$plain, '+'], $groupManager->getMembers(self::GROUP));
    }

    public function testAnAnonymousVisitorIsNotAnAdministratorWhateverTheAdminsGroupHolds()
    {
        unset($_SESSION['user']);

        $this->assertFalse($this->getWiki()->UserIsAdmin());
    }
}
