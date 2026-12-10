<?php

namespace YesWiki\Test\Core\Service;

use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\Service\TripleStore;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * An ownerless page goes to a member only when its own read and write ACLs already let them in, and never when it is a form, a list or an entry.
 */
class PageClaimTest extends YesWikiTestCase
{
    private const MEMBER = 'PageClaimMember';
    private const ADMIN_ONLY = 'PageClaimAdminOnlyPage';
    private const OPEN = 'PageClaimOpenPage';
    private const TYPED = 'PageClaimTypedPage';

    private $wiki;
    private $pageManager;
    private $aclService;
    private $tripleStore;
    private $userManager;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->pageManager = $this->wiki->services->get(PageManager::class);
        $this->aclService = $this->wiki->services->get(AclService::class);
        $this->tripleStore = $this->wiki->services->get(TripleStore::class);
        $this->userManager = $this->wiki->services->get(UserManager::class);
        $this->wiki->services->get(AuthController::class)->logout();

        $this->page(self::ADMIN_ONLY, '@admins');
        $this->page(self::OPEN, '+');
        $this->page(self::TYPED, '+');
        $this->tripleStore->create(self::TYPED, TripleStore::TYPE_URI, 'formulaire', '', '');

        if (!$this->userManager->getOneByName(self::MEMBER)) {
            $this->userManager->create(['name' => self::MEMBER, 'email' => 'pageclaimmember@example.com', 'password' => 'a-long-enough-password']);
        }
        $this->wiki->services->get(AuthController::class)->login($this->userManager->getOneByName(self::MEMBER));
    }

    protected function tearDown(): void
    {
        $this->wiki->services->get(AuthController::class)->logout();
        $this->tripleStore->delete(self::TYPED, TripleStore::TYPE_URI, null, '', '');
        foreach ([self::ADMIN_ONLY, self::OPEN, self::TYPED] as $tag) {
            $this->pageManager->deleteOrphaned($tag);
            $this->aclService->delete($tag);
        }
        if ($user = $this->userManager->getOneByName(self::MEMBER)) {
            $this->userManager->delete($user);
        }
    }

    public function testAMemberCannotClaimAPageOnlyAdminsMayWrite()
    {
        $this->assertFalse($this->aclService->mayClaim(self::ADMIN_ONLY));
    }

    public function testAMemberCannotClaimAPageTheyMayWriteButNotRead()
    {
        $this->aclService->save(self::OPEN, 'read', '@admins');

        $this->assertFalse($this->aclService->mayClaim(self::OPEN));
    }

    public function testAMemberCannotClaimAForm()
    {
        $this->assertFalse($this->aclService->mayClaim(self::TYPED));
    }

    public function testAMemberClaimsAnOwnerlessPageTheyMayWrite()
    {
        $this->assertTrue($this->aclService->mayClaim(self::OPEN));
    }

    public function testNobodyClaimsAPageThatHasAnOwner()
    {
        $this->pageManager->setOwner(self::OPEN, self::MEMBER);

        $this->assertFalse($this->aclService->mayClaim(self::OPEN));
    }

    private function page(string $tag, string $writeAcl): void
    {
        $this->pageManager->save($tag, 'claim me', '', true);
        $this->aclService->save($tag, 'write', $writeAcl);
    }
}
