<?php

namespace YesWiki\Test\Actions;

use Symfony\Component\HttpFoundation\Request;
use YesWiki\Contact\Service\MailSubscriptions;
use YesWiki\Core\Controller\ApiController;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\FavoritesManager;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\Service\TripleStore;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * Nothing that works on a page a reader names, render, favorites, subscriptions, shows them a page they may not read.
 */
class RestrictedPageContextTest extends YesWikiTestCase
{
    private const RESTRICTED = 'RestrictedPageContextSecret';
    private const PUBLIC = 'RestrictedPageContextPublic';
    private const READER = 'RestrictedPageContextReader';
    private const SECRET_HEADING = 'Restricted context secret heading';

    private $wiki;
    private $savedTag;
    private $savedPage;
    private $savedRequest;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->savedTag = $this->wiki->tag;
        $this->savedPage = $this->wiki->page;
        $this->savedRequest = $this->wiki->request ?? null;
        $pages = $this->wiki->services->get(PageManager::class);
        $acls = $this->wiki->services->get(AclService::class);
        $pages->save(self::RESTRICTED, '====== ' . self::SECRET_HEADING . " ======\nsecret body", '', true);
        $pages->save(self::PUBLIC, "====== Public context heading ======\npublic body", '', true);
        $acls->save(self::RESTRICTED, 'read', '@admins');
        $acls->save(self::PUBLIC, 'read', '*');
        $users = $this->wiki->services->get(UserManager::class);
        if (!$users->getOneByName(self::READER)) {
            $users->create(['name' => self::READER, 'email' => 'restrictedpagecontext@example.com', 'password' => 'a-long-enough-password']);
        }
        $this->wiki->services->get(AuthController::class)->logout();
    }

    protected function tearDown(): void
    {
        $this->wiki->services->get(AuthController::class)->logout();
        $this->wiki->tag = $this->savedTag;
        $this->wiki->page = $this->savedPage;
        $this->wiki->request = $this->savedRequest;
        unset($_GET['content']);
        $triples = $this->wiki->services->get(TripleStore::class);
        foreach ([self::RESTRICTED, self::PUBLIC] as $tag) {
            $triples->delete($tag, FavoritesManager::TYPE_URI, null, '', '');
            $this->wiki->services->get(MailSubscriptions::class)->unsubscribe($tag, self::READER);
            $this->wiki->services->get(PageManager::class)->deleteOrphaned($tag);
            $this->wiki->services->get(AclService::class)->delete($tag);
        }
        $users = $this->wiki->services->get(UserManager::class);
        if ($user = $users->getOneByName(self::READER)) {
            $users->delete($user);
        }
    }

    private function logInAsReader(): void
    {
        $users = $this->wiki->services->get(UserManager::class);
        $this->wiki->services->get(AuthController::class)->login($users->getOneByName(self::READER));
    }

    private function onPage(string $tag): void
    {
        $this->wiki->tag = $tag;
        $this->wiki->page = $this->wiki->services->get(PageManager::class)->getOne($tag, null, false, true);
    }

    private function render(string $tag, string $content): string
    {
        $this->onPage($tag);
        $_GET['content'] = $content;

        return $this->wiki->Method('render');
    }

    public function testRenderRefusesTheContextOfAPageTheVisitorCannotRead()
    {
        $output = $this->render(self::RESTRICTED, '{{toc}}');

        $this->assertStringNotContainsString(self::SECRET_HEADING, $output);
        $this->assertStringContainsString(_t('DENY_READ'), $output);
    }

    public function testRenderStillWorksOnAReadablePage()
    {
        $this->assertStringContainsString('rendered marker', $this->render(self::PUBLIC, 'rendered marker'));
    }

    public function testTheTableOfContentsListsTheBodyBeingRendered()
    {
        $this->onPage(self::RESTRICTED);
        $this->wiki->page['body'] = "====== Shown heading ======\n{{toc}}";

        $output = $this->wiki->Format($this->wiki->page['body']);

        $this->assertStringContainsString('Shown heading', $output);
        $this->assertStringNotContainsString(self::SECRET_HEADING, $output);
    }

    public function testAUserCannotSubscribeToAPageTheyCannotRead()
    {
        $this->logInAsReader();
        $this->onPage(self::RESTRICTED);
        $this->wiki->request = Request::create('/?' . self::RESTRICTED);

        $this->assertSame('', $this->wiki->Action('mailperiod'));
    }

    public function testAUserCannotMarkAPageTheyCannotReadAsFavorite()
    {
        $this->logInAsReader();
        $this->wiki->request = Request::create('/', 'POST', ['property' => FavoritesManager::TYPE_URI]);
        $controller = new ApiController();
        $controller->setWiki($this->wiki);

        $refused = $controller->setTriple(self::RESTRICTED);
        $accepted = $controller->setTriple(self::PUBLIC);

        $this->assertSame(403, $refused->getStatusCode());
        $this->assertSame(200, $accepted->getStatusCode());
        $this->assertFalse($this->wiki->services->get(FavoritesManager::class)->isUserFavorite(self::READER, self::RESTRICTED));
    }

    public function testMyFavoritesShowsNothingOfAPageTheUserCannotRead()
    {
        $triples = $this->wiki->services->get(TripleStore::class);
        foreach ([self::RESTRICTED, self::PUBLIC] as $tag) {
            $triples->create($tag, FavoritesManager::TYPE_URI, json_encode(['user' => self::READER, 'date' => '2026-01-01 00:00:00']), '', '');
        }
        $this->logInAsReader();
        $this->onPage(self::PUBLIC);

        $output = $this->wiki->Action('myfavorites template="my-favorites-with-titles.twig"');

        $this->assertStringNotContainsString(self::SECRET_HEADING, $output);
        $this->assertStringContainsString('Public context heading', $output);
    }
}
