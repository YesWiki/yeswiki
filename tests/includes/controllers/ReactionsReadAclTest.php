<?php

namespace YesWiki\Test\Core\Controller;

use Symfony\Component\HttpFoundation\Request;
use YesWiki\Core\Controller\ApiController;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\Service\ReactionManager;
use YesWiki\Core\Service\TripleStore;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * Reactions on a page are listed to, and cast by, only who may read that page.
 */
class ReactionsReadAclTest extends YesWikiTestCase
{
    private const PRIVATE_PAGE = 'ReactionsReadAclPrivatePage';
    private const PUBLIC_PAGE = 'ReactionsReadAclPublicPage';
    private const PRIVATE_TITLE = 'ReactionsReadAcl secret poll';
    private const PUBLIC_TITLE = 'ReactionsReadAcl open poll';
    private const MEMBER = 'ReactionsReadAclMember';
    private const VOTER = 'ReactionsReadAclVoter';

    private $wiki;
    private $pageManager;
    private $aclService;
    private $tripleStore;
    private $userManager;
    private $controller;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->pageManager = $this->wiki->services->get(PageManager::class);
        $this->aclService = $this->wiki->services->get(AclService::class);
        $this->tripleStore = $this->wiki->services->get(TripleStore::class);
        $this->userManager = $this->wiki->services->get(UserManager::class);
        $this->controller = new ApiController();
        $this->controller->setWiki($this->wiki);
        $this->wiki->services->get(AuthController::class)->logout();

        $this->page(self::PRIVATE_PAGE, self::PRIVATE_TITLE, '@admins');
        $this->page(self::PUBLIC_PAGE, self::PUBLIC_TITLE, '*');
        foreach ([self::MEMBER, self::VOTER] as $name) {
            if (!$this->userManager->getOneByName($name)) {
                $this->userManager->create(['name' => $name, 'email' => 'reactionsreadacl' . md5($name) . '@example.com', 'password' => 'a-long-enough-password']);
            }
        }
        $this->vote(self::PRIVATE_PAGE, self::PRIVATE_TITLE, self::VOTER);
        $this->vote(self::PUBLIC_PAGE, self::PUBLIC_TITLE, self::VOTER);
    }

    protected function tearDown(): void
    {
        $this->wiki->services->get(AuthController::class)->logout();
        foreach ([self::PRIVATE_PAGE, self::PUBLIC_PAGE] as $tag) {
            $this->tripleStore->delete($tag, ReactionManager::TYPE_URI, null, '', '');
            $this->pageManager->deleteOrphaned($tag);
            $this->aclService->delete($tag);
        }
        foreach ([self::MEMBER, self::VOTER] as $name) {
            if ($user = $this->userManager->getOneByName($name)) {
                $this->userManager->delete($user);
            }
        }
    }

    public function testAnonymousListingLeavesOutTheReactionsOfAPrivatePage()
    {
        $keys = array_keys($this->wiki->services->get(ReactionManager::class)->getReactions());

        $this->assertContains($this->key(self::PUBLIC_TITLE, self::PUBLIC_PAGE), $keys);
        $this->assertNotContains($this->key(self::PRIVATE_TITLE, self::PRIVATE_PAGE), $keys);
    }

    public function testAMemberCannotVoteOnAPageTheyCannotRead()
    {
        $this->logIn(self::MEMBER);
        $response = $this->post(self::PRIVATE_PAGE, self::PRIVATE_TITLE);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertCount(1, $this->tripleStore->getAll(self::PRIVATE_PAGE, ReactionManager::TYPE_URI, '', ''));
    }

    public function testAMemberVotesOnAPageTheyCanRead()
    {
        $this->logIn(self::MEMBER);
        $response = $this->post(self::PUBLIC_PAGE, self::PUBLIC_TITLE);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(2, $this->tripleStore->getAll(self::PUBLIC_PAGE, ReactionManager::TYPE_URI, '', ''));
    }

    public function testAMemberCannotListTheReactionsOfAnotherUser()
    {
        $this->logIn(self::MEMBER);

        $this->assertSame(403, $this->controller->getAllReactionsFromUser(self::VOTER)->getStatusCode());
    }

    public function testAUserListsOnlyTheirReactionsOnPagesTheyCanRead()
    {
        $this->logIn(self::VOTER);
        $response = $this->controller->getAllReactionsFromUser(self::VOTER);
        $keys = array_keys(json_decode($response->getContent(), true));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([$this->key(self::PUBLIC_TITLE, self::PUBLIC_PAGE)], $keys);
    }

    private function page(string $tag, string $title, string $readAcl): void
    {
        $this->pageManager->save($tag, "{{reactions title=\"$title\" labels=\"yes,no\"}}", '', true);
        $this->aclService->save($tag, 'read', $readAcl);
    }

    private function vote(string $tag, string $title, string $user): void
    {
        $this->tripleStore->create($tag, ReactionManager::TYPE_URI, json_encode([
            'user' => $user,
            'idReaction' => \URLify::slug($title),
            'id' => 'yes',
            'date' => '2026-12-09 10:00:00',
        ]), '', '');
    }

    private function post(string $tag, string $title)
    {
        $body = ['username' => self::MEMBER, 'reactionid' => \URLify::slug($title), 'pagetag' => $tag, 'id' => 'no'];
        $this->wiki->request = Request::create('/?api/reactions', 'POST', $body);

        return $this->controller->addReactionFromUser();
    }

    private function key(string $title, string $tag): string
    {
        return \URLify::slug($title) . '|' . $tag;
    }

    private function logIn(string $name): void
    {
        $this->wiki->services->get(AuthController::class)->login($this->userManager->getOneByName($name));
    }
}
