<?php

namespace YesWiki\Test\Social;

use Symfony\Component\HttpFoundation\Request;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Exception\ReservedTagException;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\RequestScope;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Social\Service\CommentService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A comment edit is authorized against the comment it rewrites, never against the parent page named in the request (GHSA-894w-63wr-8x5r). */
class CommentServiceTest extends YesWikiTestCase
{
    private const VICTIM = 'CommentServiceVictimPage';
    private const OWN = 'CommentServiceOwnPage';
    private const COMMENT = 'Comment900001';
    private const AUTHOR = 'CommentServiceAuthor';
    private const STRANGER = 'CommentServiceStranger';

    private \YesWiki\Core\YesWikiRuntime $wiki;
    private PageManager $pageManager;
    private AclService $aclService;
    private CommentService $commentService;
    private UserManager $userManager;
    private ?Request $requestWas = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->wiki = $this->getWiki();
        $this->pageManager = $this->wiki->services->get(PageManager::class);
        $this->aclService = $this->wiki->services->get(AclService::class);
        $this->commentService = $this->wiki->services->get(CommentService::class);
        $this->userManager = $this->wiki->services->get(UserManager::class);

        $currentRequest = $this->wiki->services->get(CurrentRequest::class);
        $this->requestWas = $currentRequest->get();
        $currentRequest->replace(new Request([], self::validBotGuardFields($this->wiki)));

        $this->user(self::AUTHOR);
        $this->user(self::STRANGER);

        $this->logIn(self::STRANGER);
        $this->page(self::VICTIM, self::STRANGER, '@admins');
        $this->logIn(self::AUTHOR);
        $this->page(self::OWN, self::AUTHOR, '+');

        $this->pageManager->save(self::COMMENT, [PageBody::CONTENT => 'a comment'], self::OWN, true);
        $this->aclService->save(self::COMMENT, 'read', '*');
        $this->aclService->save(self::COMMENT, 'write', self::AUTHOR);
        $this->aclService->save(self::COMMENT, 'comment', '');
    }

    protected function tearDown(): void
    {
        foreach ([self::COMMENT, self::VICTIM, self::OWN] as $tag) {
            $this->pageManager->deleteOrphaned($tag);
            $this->aclService->delete($tag);
        }
        foreach ([self::AUTHOR, self::STRANGER] as $name) {
            if ($user = $this->userManager->getOneByName($name)) {
                $this->userManager->delete($user);
            }
        }
        $this->wiki->services->get(AuthenticationService::class)->logout();
        if ($this->requestWas !== null) {
            $this->wiki->services->get(CurrentRequest::class)->replace($this->requestWas);
        }
        self::restoreBotGuard($this->wiki);
        parent::tearDown();
    }

    private function user(string $name): void
    {
        if (!$this->userManager->getOneByName($name)) {
            $this->userManager->create($name, strtolower($name) . '@example.com', 'a-long-enough-password');
        }
    }

    private function logIn(string $name): void
    {
        $user = $this->userManager->getOneByName($name);
        $this->assertNotNull($user, "the fixture account $name was not created");
        $this->wiki->services->get(AuthenticationService::class)->login($user);
    }

    private function page(string $tag, string $owner, string $commentAcl): void
    {
        $this->pageManager->save($tag, [PageBody::CONTENT => "the body of $tag"], '', true);
        $this->aclService->save($tag, 'read', '*');
        $this->aclService->save($tag, 'write', $owner);
        $this->aclService->save($tag, 'comment', $commentAcl);
    }

    /** @return array<string, string> */
    private function post(string $parent, string $body): array
    {
        return ['pagetag' => $parent, 'body' => $body];
    }

    private function body(string $tag): ?string
    {
        $page = $this->pageManager->getOne($tag, null, false, true);

        return $page === null ? null : PageBody::content($page['body'] ?? []);
    }

    private function parentOf(string $tag): ?string
    {
        $page = $this->pageManager->getOne($tag, null, false, true);

        return $page === null ? null : ($page['parent'] ?? null);
    }

    public function testAPageCannotBeOverwrittenThroughACommentEdit(): void
    {
        $result = $this->commentService->addCommentIfAuthorized($this->post(self::OWN, 'hijacked'), self::VICTIM);

        $this->assertSame(404, $result['code']);
        $this->assertSame('the body of ' . self::VICTIM, $this->body(self::VICTIM));
        $this->assertSame('', $this->parentOf(self::VICTIM));
    }

    public function testACommentTagThatDoesNotExistIsNotCreatedFromScratch(): void
    {
        $result = $this->commentService->addCommentIfAuthorized($this->post(self::OWN, 'hijacked'), 'Comment900002');

        $this->assertSame(404, $result['code']);
        $this->assertNull($this->body('Comment900002'));
    }

    public function testSomebodyElsesCommentCannotBeRewritten(): void
    {
        $this->logIn(self::STRANGER);

        $result = $this->commentService->addCommentIfAuthorized($this->post(self::OWN, 'hijacked'), self::COMMENT);

        $this->assertSame(403, $result['code']);
        $this->assertSame('a comment', $this->body(self::COMMENT));
    }

    public function testACommentCannotBeMovedToAnotherPage(): void
    {
        $result = $this->commentService->addCommentIfAuthorized($this->post(self::VICTIM, 'reparented'), self::COMMENT);

        $this->assertSame(200, $result['code']);
        $this->assertSame(self::OWN, $this->parentOf(self::COMMENT));
    }

    public function testTheAuthorCanStillRewriteTheirOwnComment(): void
    {
        $result = $this->commentService->addCommentIfAuthorized($this->post(self::OWN, 'second thoughts'), self::COMMENT);

        $this->assertSame(200, $result['code']);
        $this->assertSame('second thoughts', $this->body(self::COMMENT));
    }

    /** A worker serves many requests: the page shown again on the next one still carries its comments. */
    public function testAPageShowsItsCommentsAgainOnTheNextRequest(): void
    {
        if (!$this->wiki->services->get(RuntimeConfig::class)['comments_activated']) {
            $this->markTestSkipped('comments are switched off on this wiki');
        }

        $first = $this->commentService->renderCommentsForPage(self::OWN);
        $this->wiki->services->get(RequestScope::class)->startNewRequest();
        $second = $this->commentService->renderCommentsForPage(self::OWN);

        $this->assertStringContainsString('a comment', $first);
        $withoutGuard = fn (string $html): string => (string)preg_replace(['/value="\d+\.[0-9a-f]{32}\.[0-9a-f]{64}"/', '/challenge="[^"]*"/'], '', $html);
        $this->assertSame($withoutGuard($first), $withoutGuard($second), 'the second request lost the comments the first one rendered');
    }

    private function nextCommentNumber(): int
    {
        $db = $this->wiki->services->get(DbService::class);
        $numericTag = $db->dialect()->castToInteger('SUBSTRING(tag, 8)');
        $row = $db->loadSingle("SELECT MAX({$numericTag}) AS n FROM {$db->prefixTable('pages')} WHERE tag LIKE 'Comment%'");

        return intval($row['n'] ?? 0) + 1;
    }

    /** @return list<string> */
    private function newCommentsOn(string $parent): array
    {
        $db = $this->wiki->services->get(DbService::class);
        $rows = $db->loadAll("SELECT tag FROM {$db->prefixTable('pages')} WHERE parent = ? AND latest = 'Y' AND tag != ?", [$parent, self::COMMENT]);

        return array_map('strval', array_column($rows, 'tag'));
    }

    public function testAnOrdinaryPageCannotBeCreatedUnderACommentName(): void
    {
        $this->logIn(self::STRANGER);
        $tag = 'Comment' . $this->nextCommentNumber();

        try {
            $this->pageManager->save($tag, [PageBody::CONTENT => 'reserved']);
            $refused = false;
        } catch (ReservedTagException) {
            $refused = true;
        }

        $this->assertTrue($refused);
        $this->assertNull($this->body($tag));
    }

    public function testANewCommentNeverLandsInAPageSomebodyElseCreated(): void
    {
        $this->logIn(self::STRANGER);
        $squatted = 'Comment' . $this->nextCommentNumber();
        $this->pageManager->save($squatted, [PageBody::CONTENT => 'reserved'], '', true);
        $created = [];

        try {
            $this->logIn(self::AUTHOR);
            $result = $this->commentService->addCommentIfAuthorized($this->post(self::OWN, 'a fresh comment'));
            $created = $this->newCommentsOn(self::OWN);

            $this->assertSame(200, $result['code']);
            $this->assertCount(1, $created);
            $this->assertNotSame($squatted, $created[0]);
            $this->assertSame('reserved', $this->body($squatted));
            $this->assertSame(self::AUTHOR, $this->pageManager->getOne($created[0], null, false, true)['owner'] ?? null);
        } finally {
            foreach (array_merge([$squatted], $created) as $tag) {
                $this->pageManager->deleteOrphaned($tag);
            }
        }
    }
}
