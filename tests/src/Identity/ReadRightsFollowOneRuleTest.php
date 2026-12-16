<?php

namespace YesWiki\Test\Identity;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use YesWiki\Content\Api\FileApiController;
use YesWiki\Content\Api\PageApiController;
use YesWiki\Content\Api\RelationApiController;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\Trash;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\Queue\QueueConsumer;
use YesWiki\Kernel\Service\RequestScope;
use YesWiki\Search\Service\SearchIndexer;
use YesWiki\Search\Service\SearchIndexQuery;
use YesWiki\Search\Service\SearchIndexSchema;
use YesWiki\Social\Service\CommentService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** What a reader may not open, no listing, search or API hands them either. */
class ReadRightsFollowOneRuleTest extends YesWikiTestCase
{
    private const PAGE = 'ReadRightsOneRulePage';
    private const FILE = 'ReadRightsOneRuleFile';
    private const COMMENTS = ['Comment99900020', 'Comment99900021', 'Comment99900022', 'Comment99900023'];
    private const WORD = 'zqsecretmot';

    /** @var list<string> */
    private array $users = [];

    /** @var array<string, array<string, mixed>> the form bodies this test changed, by tag */
    private array $forms = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->clean();
        self::actAs(null);
    }

    protected function tearDown(): void
    {
        foreach ($this->forms as $tag => $body) {
            $this->get(PageManager::class)->save($tag, $body, '', true);
        }
        $this->get(RequestScope::class)->startNewRequest();
        $this->clean();
        foreach ($this->users as $name) {
            $user = $this->get(UserManager::class)->getOneByName($name);
            if ($user) {
                $this->get(UserManager::class)->delete($user);
            }
        }
        self::actAs(null);
        parent::tearDown();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $service
     *
     * @return T
     */
    private function get(string $service): object
    {
        return self::getWiki()->services->get($service);
    }

    private function clean(): void
    {
        foreach ([...self::COMMENTS, self::PAGE, self::FILE] as $tag) {
            $this->get(PageManager::class)->deleteOrphaned($tag);
        }
    }

    private function page(?string $read, string $content = self::WORD): void
    {
        $this->get(PageManager::class)->save(self::PAGE, [PageBody::TITLE => self::PAGE, PageBody::CONTENT => $content], '', true);
        if ($read !== null) {
            $this->get(AclService::class)->save(self::PAGE, 'read', $read);
        }
        $this->get(SearchIndexer::class)->index(self::PAGE);
    }

    private function thread(): void
    {
        $parent = self::PAGE;
        foreach (self::COMMENTS as $tag) {
            $this->get(PageManager::class)->save($tag, [PageBody::CONTENT => self::WORD . ' ' . $tag], $parent, true);
            $this->get(AclService::class)->save($tag, 'read', '*');
            $this->get(SearchIndexer::class)->index($tag);
            $parent = $tag;
        }
    }

    private function signUp(string $name): void
    {
        $this->users[] = $name;
        $this->get(UserManager::class)->create($name, $name . '@example.com', 'a-long-enough-password');
    }

    /** @return list<string> */
    private function found(string $word = self::WORD): array
    {
        $this->get(RequestScope::class)->startNewRequest();

        return array_column($this->get(SearchIndexQuery::class)->search($word, null, 200)['results'], 'tag');
    }

    private function restrictedField(string $contentType): string
    {
        $form = $this->get(FormManager::class)->getByContentType($contentType);
        $this->assertNotNull($form);
        $tag = (string)$form['tag'];
        $body = $this->get(PageManager::class)->getOne($tag, null, false, true)['body'] ?? [];
        $this->forms[$tag] = $body;
        $body['template'][] = ['type' => 'texte', 'name' => 'bf_zq_note', 'label' => 'Note', 'read_access' => '@admins'];
        $this->get(PageManager::class)->save($tag, $body, '', true);
        $this->get(RequestScope::class)->startNewRequest();

        return (string)$form['id'];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function lists(): array
    {
        return [
            'a name inside a group name' => ['@admins', 'zqmin'],
            'a plus inside a name' => ['zqjean+asso', 'zqpaul'],
            'a star in a comment line' => ["# note * interne\n@admins", ''],
            'a denied name that holds the reader\'s' => ["*\n!zqannabelle", 'zqanna'],
            'anybody signed in' => ['+', 'zqpaul'],
            'nobody signed in' => ['+', ''],
            'everybody but one' => ['!zqpaul', 'zqpaul'],
            'the name in another case' => ['ZQPAUL', 'zqpaul'],
            'a blank default' => ['*', ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lists')]
    public function testListingAndSearchAgreeWithOpening(string $read, string $reader): void
    {
        if ($reader !== '') {
            $this->signUp($reader);
        }
        $this->page($read);
        self::actAs($reader === '' ? null : $reader);
        $opens = $this->get(AclService::class)->hasAccess('read', self::PAGE);

        $this->assertSame($opens, in_array(self::PAGE, $this->found(), true), 'the search');
        $this->assertSame($opens, in_array(self::PAGE, $this->get(PageManager::class)->getReadablePageTags(), true), 'the listing');
    }

    public function testANameInsideAGroupNameDoesNotReadTheGroupsPages(): void
    {
        $this->signUp('min');
        $this->page('@admins');
        self::actAs('min');

        $this->assertFalse($this->get(AclService::class)->hasAccess('read', self::PAGE));
        $this->assertNotContains(self::PAGE, $this->found());
        $this->assertStringNotContainsString(self::WORD, (string)$this->get(PageApiController::class)->getAllPages(new Request())->getContent());
    }

    public function testTheOwnerFindsTheirOwnPage(): void
    {
        $this->signUp('zqpaul');
        $this->page('@admins');
        $this->get(PageManager::class)->setOwner(self::PAGE, 'zqpaul');
        $this->get(SearchIndexer::class)->index(self::PAGE);
        self::actAs('zqpaul');

        $this->assertContains(self::PAGE, $this->found());
    }

    public function testThePageApiBlanksARestrictedField(): void
    {
        $this->restrictedField(PageType::PAGE);
        $this->get(PageManager::class)->save(self::PAGE, [PageBody::CONTENT => 'bonjour', 'bf_zq_note' => self::WORD], '', true);
        $this->get(AclService::class)->save(self::PAGE, 'read', '*');
        $api = $this->get(PageApiController::class);

        $this->assertStringNotContainsString(self::WORD, (string)$api->getAllPages(new Request())->getContent());
        $one = (string)$api->getPage(new Request(), self::PAGE)->getContent();
        $this->assertStringContainsString('bonjour', $one);
        $this->assertStringNotContainsString(self::WORD, $one);

        self::actAs(self::adminName());
        $this->assertStringContainsString(self::WORD, (string)$api->getPage(new Request(), self::PAGE)->getContent());
    }

    public function testTheFileApiBlanksARestrictedField(): void
    {
        $this->restrictedField(PageType::FILE);
        $this->get(PageManager::class)->save(self::FILE, ['original_filename' => 'zq.txt', 'mime_type' => 'text/plain', 'bf_zq_note' => self::WORD], '', true, null, PageType::FILE);
        $this->get(AclService::class)->save(self::FILE, 'read', '*');

        $files = (string)$this->get(FileApiController::class)->getFiles(new Request())->getContent();

        $this->assertStringContainsString(self::FILE, $files);
        $this->assertStringNotContainsString(self::WORD, $files);
    }

    public function testARelationCannotNameAnEntryTheVisitorMayNotRead(): void
    {
        $this->page('@admins');
        $posted = $_POST;
        $_POST = ['bf_relation' => 'contact', 'bf_fiche2' => self::PAGE];

        try {
            $this->expectException(AccessDeniedHttpException::class);
            $this->get(RelationApiController::class)->createRelation();
        } finally {
            $_POST = $posted;
        }
    }

    public function testACommentIsFoundOnlyByWhoReadsItsPage(): void
    {
        $this->page('*');
        $this->thread();
        $this->assertEqualsCanonicalizing([self::PAGE, ...self::COMMENTS], $this->found());

        $this->get(AclService::class)->save(self::PAGE, 'read', '@admins');
        $this->assertSame([], $this->found(), 'before any reindexing');

        self::actAs(self::adminName());
        $this->assertCount(5, $this->found());
    }

    public function testDeletingAPageTakesItsWholeThreadOutOfTheIndex(): void
    {
        $this->page('*');
        $this->thread();
        $this->get(PageManager::class)->deleteOrphaned(self::PAGE);

        $this->assertSame([], $this->indexedTags());
        foreach (self::COMMENTS as $tag) {
            $this->assertNull($this->get(PageManager::class)->getOne($tag, null, false, true));
        }
    }

    public function testTheTrashTakesCommentsOutOfTheIndexAndBringsThemBack(): void
    {
        $this->page('*');
        $this->thread();
        $this->get(Trash::class)->trash(self::PAGE);
        $this->assertSame([], $this->indexedTags());

        $this->get(Trash::class)->restore(self::PAGE);
        self::reindexWaitingContents(self::getWiki());
        $this->assertCount(5, $this->found());
    }

    public function testDeletingACommentDeletesEveryAnswer(): void
    {
        $this->page('@admins');
        $this->thread();
        $this->get(CommentService::class)->delete(self::COMMENTS[0]);

        $this->assertNull($this->get(PageManager::class)->getOne(self::COMMENTS[3], null, false, true));
    }

    public function testAnAnswerWhoseThreadIsGoneIsNotReadable(): void
    {
        $this->page('@admins');
        $this->thread();
        $this->get(DbService::class)->query("DELETE FROM {$this->get(DbService::class)->prefixTable('pages')} WHERE tag IN (?, ?)", [self::COMMENTS[0], self::COMMENTS[1]]);
        $this->get(RequestScope::class)->startNewRequest();

        $this->assertFalse($this->get(AclService::class)->hasAccess('read', self::COMMENTS[3]));
        $this->assertSame([], $this->found());
    }

    public function testTheParentOfACommentIsForgottenWithTheRequest(): void
    {
        $this->page('@admins');
        $this->get(AclService::class)->hasAccess('read', self::COMMENTS[0]);
        $this->thread();
        $this->get(RequestScope::class)->startNewRequest();

        $this->assertFalse($this->get(AclService::class)->hasAccess('read', self::COMMENTS[0]));
    }

    public function testRestrictingAFieldOfThePageFormQueuesThePages(): void
    {
        $this->page('*');
        $this->thread();
        $formId = $this->restrictedField(PageType::PAGE);
        self::reindexWaitingContents(self::getWiki());
        $this->get(PageManager::class)->save(self::PAGE, [PageBody::CONTENT => 'bonjour', 'bf_zq_note' => 'zqinterne'], '', true);
        $this->get(DbService::class)->query("UPDATE {$this->get(SearchIndexSchema::class)->table()} SET text = 'zqinterne' WHERE tag = ?", [self::PAGE]);

        $this->assertGreaterThanOrEqual(5, $this->get(SearchIndexer::class)->enqueueForm($formId));
        self::reindexWaitingContents(self::getWiki());
        $this->assertSame([], $this->found('zqinterne'));
    }

    public function testAConsumerReadsTheFormsAgainBetweenTwoMessages(): void
    {
        $formId = $this->restrictedField(PageType::PAGE);
        $forms = $this->get(FormManager::class);
        $forms->getOne($formId);
        $db = $this->get(DbService::class);
        $row = $db->loadSingle("SELECT id, body FROM {$db->prefixTable('pages')} WHERE tag = ? AND latest = 'Y'", [array_key_first($this->forms)]);
        $this->assertNotNull($row);
        $db->query("UPDATE {$db->prefixTable('pages')} SET body = ? WHERE id = ?", [str_replace('bf_zq_note', 'bf_zq_other', (string)($row['body'] ?? '')), $row['id'] ?? 0]);

        $this->get(QueueConsumer::class)->onMessageReceived(new WorkerMessageReceivedEvent(new Envelope(new \stdClass()), 'queue'));

        $this->assertStringContainsString('bf_zq_other', (string)json_encode($forms->getOne($formId)['template'] ?? ''));
    }

    public function testTheNextReaderDoesNotInheritTheFieldRightsOfTheOneBefore(): void
    {
        $this->restrictedField(PageType::PAGE);
        $this->get(PageManager::class)->save(self::PAGE, [PageBody::CONTENT => 'bonjour', 'bf_zq_note' => self::WORD], '', true);
        $this->get(AclService::class)->save(self::PAGE, 'read', '*');
        $this->get(SearchIndexer::class)->index(self::PAGE);

        self::actAs(self::adminName());
        $this->assertSame([self::PAGE], $this->found());
        self::actAs(null);
        $this->assertSame([], $this->found());
    }

    public function testAPageWithoutItsOwnAclFollowsTheDefaultWithoutReindexing(): void
    {
        $this->page('*');
        $db = $this->get(DbService::class);
        $db->query("UPDATE {$db->prefixTable('pages')} SET metadata = NULL WHERE tag = ?", [self::PAGE]);
        $this->get(RequestScope::class)->startNewRequest();
        $this->get(SearchIndexer::class)->index(self::PAGE);

        $this->assertSame('', $db->scalar("SELECT page_read_acl FROM {$this->get(SearchIndexSchema::class)->table()} WHERE tag = ?", null, [self::PAGE]));
    }

    public function testTheIndexForgetsWhatNoLongerExists(): void
    {
        $this->page('*');
        $db = $this->get(DbService::class);
        $db->query("DELETE FROM {$db->prefixTable('pages')} WHERE tag = ?", [self::PAGE]);

        $this->get(SearchIndexer::class)->forgetDeleted();

        $this->assertSame([], $this->indexedTags());
    }

    /** @return list<string> */
    private function indexedTags(): array
    {
        $tags = [self::PAGE, ...self::COMMENTS];

        return array_column($this->get(DbService::class)->loadAll(
            "SELECT DISTINCT tag FROM {$this->get(SearchIndexSchema::class)->table()} WHERE tag IN (?, ?, ?, ?, ?)",
            $tags
        ), 'tag');
    }
}
