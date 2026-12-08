<?php

namespace YesWiki\Test\Core\Service;

use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\CommentService;
use YesWiki\Core\Service\PageManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * A comment, and every reply under it, is readable only by who may read the page it hangs on.
 */
class CommentReadAclTest extends YesWikiTestCase
{
    private const PRIVATE_PAGE = 'CommentReadAclPrivatePage';
    private const PUBLIC_PAGE = 'CommentReadAclPublicPage';
    private const COMMENT = 'Comment900101';
    private const REPLY = 'Comment900102';
    private const PUBLIC_COMMENT = 'Comment900103';

    private $wiki;
    private $pageManager;
    private $aclService;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->pageManager = $this->wiki->services->get(PageManager::class);
        $this->aclService = $this->wiki->services->get(AclService::class);
        $this->wiki->services->get(AuthController::class)->logout();

        $this->page(self::PRIVATE_PAGE, 'board decisions', '', '@admins');
        $this->page(self::PUBLIC_PAGE, 'open page', '', '*');
        $this->page(self::COMMENT, 'CommentReadAcl secret comment', self::PRIVATE_PAGE, '*');
        $this->page(self::REPLY, 'CommentReadAcl secret reply', self::COMMENT, '*');
        $this->page(self::PUBLIC_COMMENT, 'CommentReadAcl public comment', self::PUBLIC_PAGE, '*');
    }

    protected function tearDown(): void
    {
        foreach ([self::REPLY, self::COMMENT, self::PUBLIC_COMMENT, self::PRIVATE_PAGE, self::PUBLIC_PAGE] as $tag) {
            $this->pageManager->deleteOrphaned($tag);
            $this->aclService->delete($tag);
        }
        $this->wiki->services->get(AuthController::class)->logout();
    }

    public function testACommentOnAPrivatePageIsNotReadableAnonymously()
    {
        $this->assertFalse($this->aclService->hasAccess('read', self::COMMENT));
    }

    public function testAReplyUnderAPrivatePageIsNotReadableAnonymously()
    {
        $this->assertFalse($this->aclService->hasAccess('read', self::REPLY));
    }

    public function testACommentOnAPublicPageStaysReadable()
    {
        $this->assertTrue($this->aclService->hasAccess('read', self::PUBLIC_COMMENT));
    }

    public function testTheCommentListingsHideTheRepliesUnderAPrivatePage()
    {
        $listed = array_column($this->wiki->services->get(CommentService::class)->loadComments(''), 'tag');
        $recent = array_column($this->wiki->LoadRecentComments(), 'tag');

        foreach ([$listed, $recent] as $tags) {
            $this->assertNotContains(self::COMMENT, $tags);
            $this->assertNotContains(self::REPLY, $tags);
            $this->assertContains(self::PUBLIC_COMMENT, $tags);
        }
    }

    private function page(string $tag, string $body, string $commentOn, string $readAcl): void
    {
        $this->pageManager->save($tag, $body, $commentOn, true);
        $this->aclService->save($tag, 'read', $readAcl);
    }
}
