<?php

namespace YesWiki\Test\Content;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use YesWiki\Contact\Service\MailSubscriptions;
use YesWiki\Content\Api\TripleApiController;
use YesWiki\Content\Controller\LegacyPageController;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\FavoritesManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Render\Service\ActionRunner;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * Nothing that works on a page a reader names, render, toc, favorites, subscriptions, shows them a page they may not read.
 */
class RestrictedPageContextTest extends YesWikiTestCase
{
    private const RESTRICTED = 'RestrictedPageContextSecret';
    private const PUBLIC = 'RestrictedPageContextPublic';
    private const READER = 'RestrictedPageContextReader';
    private const SECRET_HEADING = 'Restricted context secret heading';

    private ?Request $previousRequest = null;
    private ?string $previousTag = null;

    protected function setUp(): void
    {
        parent::setUp();
        $services = $this->getWiki()->services;
        $current = $services->get(CurrentRequest::class);
        $this->previousRequest = $current->has() ? $current->get() : null;
        $this->previousTag = $services->get(PageContext::class)->getTag();
        $pages = $services->get(PageManager::class);
        $acls = $services->get(AclService::class);
        $pages->save(self::RESTRICTED, [PageBody::CONTENT => '# ' . self::SECRET_HEADING . "\n\nsecret body"], '', true);
        $pages->save(self::PUBLIC, [PageBody::CONTENT => "# Public context heading\n\npublic body"], '', true);
        $acls->save(self::RESTRICTED, 'read', '@admins');
        $acls->save(self::PUBLIC, 'read', '*');
        $users = $services->get(UserManager::class);
        if (!$users->getOneByName(self::READER)) {
            $users->create(self::READER, 'restrictedpagecontext@example.com', 'Aa1!aaaaRestricted');
        }
        $services->get(AuthenticationService::class)->logout();
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        $services->get(AuthenticationService::class)->logout();
        $services->get(PageContext::class)->setTag($this->previousTag);
        if ($this->previousRequest !== null) {
            $services->get(CurrentRequest::class)->replace($this->previousRequest);
        }
        foreach ([self::RESTRICTED, self::PUBLIC] as $tag) {
            $services->get(TripleStore::class)->delete($tag, FavoritesManager::TYPE_URI, null, '', '');
            $services->get(MailSubscriptions::class)->unsubscribe($tag, self::READER);
            $services->get(PageManager::class)->deleteOrphaned($tag);
            $services->get(AclService::class)->delete($tag);
        }
        $users = $services->get(UserManager::class);
        if ($user = $users->getOneByName(self::READER)) {
            $users->delete($user);
        }
        parent::tearDown();
    }

    private function logInAsReader(): void
    {
        $services = $this->getWiki()->services;
        $services->get(AuthenticationService::class)->login(self::requireUser($services->get(UserManager::class)->getOneByName(self::READER)));
    }

    private function onPage(string $tag, ?Request $request = null): void
    {
        $services = $this->getWiki()->services;
        $services->get(CurrentRequest::class)->replace($request ?? Request::create('/?' . $tag));
        $services->get(PageContext::class)->setTag($tag);
        $services->get(PageContext::class)->setPage($services->get(PageManager::class)->getOne($tag, null, false, true));
    }

    private function render(string $tag, string $content): string
    {
        $controller = new LegacyPageController();
        $controller->setServices($this->getWiki()->services);
        $request = Request::create('http://wiki.example/?' . $tag . '/render', 'GET', ['content' => $content]);
        $request->attributes->set('_tag', $tag);
        $request->attributes->set('_method', 'render');
        $this->getWiki()->services->get(CurrentRequest::class)->replace($request);

        return (string)$controller($request)->getContent();
    }

    public function testRenderRefusesTheContextOfAPageTheVisitorCannotRead(): void
    {
        try {
            $output = $this->render(self::RESTRICTED, '{{toc}}');
        } catch (AccessDeniedHttpException) {
            $output = '';
        }

        $this->assertStringNotContainsString(self::SECRET_HEADING, $output);
    }

    public function testRenderStillWorksOnAReadablePage(): void
    {
        $this->assertStringContainsString('rendered marker', $this->render(self::PUBLIC, 'rendered marker'));
    }

    public function testTheTableOfContentsOfAPageTheReaderCannotReadIsEmpty(): void
    {
        $this->onPage(self::RESTRICTED);

        $this->assertStringNotContainsString(self::SECRET_HEADING, (string)$this->getWiki()->services->get(ActionRunner::class)->action('toc'));
    }

    public function testAUserCannotSubscribeToAPageTheyCannotRead(): void
    {
        $this->logInAsReader();
        $this->onPage(self::RESTRICTED);

        $this->assertSame('', (string)$this->getWiki()->services->get(ActionRunner::class)->action('mailperiod'));
    }

    public function testAUserCannotMarkAPageTheyCannotReadAsFavorite(): void
    {
        $services = $this->getWiki()->services;
        $this->logInAsReader();
        $services->get(CurrentRequest::class)->replace(Request::create('/', 'POST', ['property' => FavoritesManager::TYPE_URI]));
        $controller = new TripleApiController();
        $controller->setServices($services);

        $refused = $controller->setTriple(self::RESTRICTED);
        $accepted = $controller->setTriple(self::PUBLIC);

        $this->assertSame(403, $refused->getStatusCode());
        $this->assertSame(200, $accepted->getStatusCode());
        $this->assertFalse($services->get(FavoritesManager::class)->isUserFavorite(self::READER, self::RESTRICTED));
    }

    public function testTheFavoritesListShowsNothingOfAPageTheUserCannotRead(): void
    {
        $triples = $this->getWiki()->services->get(TripleStore::class);
        foreach ([self::RESTRICTED, self::PUBLIC] as $tag) {
            $triples->create($tag, FavoritesManager::TYPE_URI, (string)json_encode(['user' => self::READER, 'date' => '2026-01-01 00:00:00']), '', '');
        }
        $this->logInAsReader();
        $this->onPage(self::PUBLIC);

        $output = (string)$this->getWiki()->services->get(ActionRunner::class)->action('userfavorites template="my-favorites-with-titles.twig"');

        $this->assertStringNotContainsString(self::SECRET_HEADING, $output);
        $this->assertStringContainsString('Public context heading', $output);
    }
}
