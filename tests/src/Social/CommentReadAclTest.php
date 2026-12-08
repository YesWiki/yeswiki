<?php

namespace YesWiki\Test\Social;

use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Social\Service\CommentService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A comment, and every reply under it, is readable only by who may read the page it hangs on. */
class CommentReadAclTest extends YesWikiTestCase
{
    private const PRIVATE_PAGE = 'CommentReadAclPrivatePage';
    private const PUBLIC_PAGE = 'CommentReadAclPublicPage';
    private const COMMENT = 'Comment900201';
    private const REPLY = 'Comment900202';
    private const PUBLIC_COMMENT = 'Comment900203';

    private PageManager $pageManager;
    private AclService $aclService;
    private CommentService $commentService;

    protected function setUp(): void
    {
        parent::setUp();
        self::actAs(null);
        $services = $this->getWiki()->services;
        $this->pageManager = $services->get(PageManager::class);
        $this->aclService = $services->get(AclService::class);
        $this->commentService = $services->get(CommentService::class);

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
        self::actAs(null);
        parent::tearDown();
    }

    public function testACommentOnAPrivatePageIsNotReadableAnonymously(): void
    {
        $this->assertFalse($this->aclService->hasAccess('read', self::COMMENT));
    }

    public function testAReplyUnderAPrivatePageIsNotReadableAnonymously(): void
    {
        $this->assertFalse($this->aclService->hasAccess('read', self::REPLY));
    }

    public function testACommentOnAPublicPageStaysReadable(): void
    {
        $this->assertTrue($this->aclService->hasAccess('read', self::PUBLIC_COMMENT));
    }

    public function testTheCommentListingsHideTheRepliesUnderAPrivatePage(): void
    {
        foreach ([$this->commentService->loadComments(''), $this->commentService->getRecentComments()] as $comments) {
            $tags = array_column($comments, 'tag');
            $this->assertNotContains(self::COMMENT, $tags);
            $this->assertNotContains(self::REPLY, $tags);
            $this->assertContains(self::PUBLIC_COMMENT, $tags);
        }
    }

    public function testRecentlyCommentedNeverHandsOverACommentUnderAPrivatePage(): void
    {
        $pages = $this->commentService->getRecentlyCommented(500);

        $this->assertNotContains(self::COMMENT, array_column($pages, 'tag'));
        $this->assertNotContains(self::REPLY, array_column($pages, 'comment_tag'));
        $this->assertContains(self::PUBLIC_COMMENT, array_column($pages, 'comment_tag'));
    }

    private function page(string $tag, string $body, string $parent, string $readAcl): void
    {
        $this->pageManager->save($tag, [PageBody::CONTENT => $body], $parent, true);
        $this->aclService->save($tag, 'read', $readAcl);
    }
}
