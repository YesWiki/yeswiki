<?php

namespace YesWiki\Test\Social;

use Symfony\Component\HttpFoundation\Request;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Social\Api\ReactionApiController;
use YesWiki\Social\Service\ReactionManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** Reactions on a page are listed to, and cast by, only who may read that page. */
class ReactionsReadAclTest extends YesWikiTestCase
{
    private const PRIVATE_PAGE = 'ReactionsReadAclPrivatePage';
    private const PUBLIC_PAGE = 'ReactionsReadAclPublicPage';
    private const PRIVATE_TITLE = 'ReactionsReadAcl secret poll';
    private const PUBLIC_TITLE = 'ReactionsReadAcl open poll';
    private const MEMBER = 'ReactionsReadAclMember';
    private const VOTER = 'ReactionsReadAclVoter';

    private PageManager $pageManager;
    private AclService $aclService;
    private TripleStore $tripleStore;
    private UserManager $userManager;
    private ReactionApiController $controller;
    private ?Request $requestWas = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::actAs(null);
        $services = $this->getWiki()->services;
        $this->pageManager = $services->get(PageManager::class);
        $this->aclService = $services->get(AclService::class);
        $this->tripleStore = $services->get(TripleStore::class);
        $this->userManager = $services->get(UserManager::class);
        $this->controller = new ReactionApiController();
        $this->controller->setServices($services);
        $currentRequest = $services->get(CurrentRequest::class);
        $this->requestWas = $currentRequest->has() ? $currentRequest->get() : null;

        $this->page(self::PRIVATE_PAGE, self::PRIVATE_TITLE, '@admins');
        $this->page(self::PUBLIC_PAGE, self::PUBLIC_TITLE, '*');
        foreach ([self::MEMBER, self::VOTER] as $name) {
            if (!$this->userManager->getOneByName($name)) {
                $this->userManager->create($name, strtolower($name) . '@example.com', 'a-long-enough-Passw0rd');
            }
        }
        $this->vote(self::PRIVATE_PAGE, self::PRIVATE_TITLE, self::VOTER);
        $this->vote(self::PUBLIC_PAGE, self::PUBLIC_TITLE, self::VOTER);
    }

    protected function tearDown(): void
    {
        self::actAs(null);
        if ($this->requestWas !== null) {
            $this->getWiki()->services->get(CurrentRequest::class)->replace($this->requestWas);
        }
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
        parent::tearDown();
    }

    public function testAnonymousListingLeavesOutTheReactionsOfAPrivatePage(): void
    {
        $keys = array_keys($this->getWiki()->services->get(ReactionManager::class)->getReactions());

        $this->assertContains($this->key(self::PUBLIC_TITLE, self::PUBLIC_PAGE), $keys);
        $this->assertNotContains($this->key(self::PRIVATE_TITLE, self::PRIVATE_PAGE), $keys);
    }

    public function testAMemberCannotVoteOnAPageTheyCannotRead(): void
    {
        self::actAs(self::MEMBER);
        $response = $this->post(self::PRIVATE_PAGE, self::PRIVATE_TITLE);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertCount(1, $this->tripleStore->getAll(self::PRIVATE_PAGE, ReactionManager::TYPE_URI, '', ''));
    }

    public function testAMemberVotesOnAPageTheyCanRead(): void
    {
        self::actAs(self::MEMBER);
        $response = $this->post(self::PUBLIC_PAGE, self::PUBLIC_TITLE);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(2, $this->tripleStore->getAll(self::PUBLIC_PAGE, ReactionManager::TYPE_URI, '', ''));
    }

    public function testAMemberCannotListTheReactionsOfAnotherUser(): void
    {
        self::actAs(self::MEMBER);

        $this->assertSame(403, $this->controller->getAllReactionsFromUser(self::VOTER)->getStatusCode());
    }

    public function testAUserListsOnlyTheirReactionsOnPagesTheyCanRead(): void
    {
        self::actAs(self::VOTER);
        $response = $this->controller->getAllReactionsFromUser(self::VOTER);
        $keys = array_keys(json_decode((string)$response->getContent(), true));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([$this->key(self::PUBLIC_TITLE, self::PUBLIC_PAGE)], $keys);
    }

    public function testListingEveryReactionIsForAdministrators(): void
    {
        foreach (['/api/reactions', '/api/reactions/{id}'] as $path) {
            $route = $this->routeAt($path);
            $this->assertSame(['@admins'], (array)$route->getOption('acl'), $path);
        }
    }

    private function routeAt(string $path): \Symfony\Component\Routing\Route
    {
        foreach ($this->getWiki()->services->get(\YesWiki\Kernel\Service\RouteProvider::class)->get()->all() as $route) {
            if ($route->getPath() === $path && in_array('GET', $route->getMethods(), true)) {
                return $route;
            }
        }
        $this->fail("no GET route at $path");
    }

    private function page(string $tag, string $title, string $readAcl): void
    {
        $this->pageManager->save($tag, [PageBody::CONTENT => "{{reactions title=\"$title\" labels=\"yes,no\"}}"], '', true);
        $this->aclService->save($tag, 'read', $readAcl);
    }

    private function vote(string $tag, string $title, string $user): void
    {
        $this->tripleStore->create($tag, ReactionManager::TYPE_URI, (string)json_encode([
            'user' => $user,
            'idReaction' => \URLify::slug($title),
            'id' => 'yes',
            'date' => '2026-12-09 10:00:00',
        ]), '', '');
    }

    private function post(string $tag, string $title): \YesWiki\Core\ApiResponse
    {
        $body = ['username' => self::MEMBER, 'reactionid' => \URLify::slug($title), 'pagetag' => $tag, 'id' => 'no'];
        $this->getWiki()->services->get(CurrentRequest::class)->replace(Request::create('/api/reactions', 'POST', $body));

        return $this->controller->addReactionFromUser();
    }

    private function key(string $title, string $tag): string
    {
        return \URLify::slug($title) . '|' . $tag;
    }
}
