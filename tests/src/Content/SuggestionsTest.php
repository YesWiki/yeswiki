<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\CoversClass;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\SuggestionReview;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Content\Service\Trash;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\ShareCredits;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Identity\Service\UserOperationsService;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Test\Core\SuggestionFixtures;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';
require_once 'tests/SuggestionFixtures.php';

/** A change to a page waits for somebody who may write it, who keeps all of it, part of it or nothing. */
#[CoversClass(Suggestions::class)]
#[CoversClass(SuggestionReview::class)]
class SuggestionsTest extends YesWikiTestCase
{
    use SuggestionFixtures;

    private const PAGE = 'SuggestTestPage';

    protected function setUp(): void
    {
        parent::setUp();
        self::actAs(self::adminName());
        $this->createPeople();
        $this->createPage(self::PAGE, [PageBody::CONTENT => 'depart', 'title' => 'Titre']);
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        parent::tearDown();
    }

    public function testWhoIsOfferedToSuggest(): void
    {
        $acls = self::service(AclService::class);
        $offered = function (?string $name) use ($acls): bool {
            self::actAs($name);

            return $acls->maySuggest(self::PAGE);
        };

        $this->assertTrue($offered(self::BOB));
        $this->assertFalse($offered(self::ALICE), 'whoever writes does not suggest');
        $this->assertFalse($offered(null));

        $acls->save(self::PAGE, 'suggest', '*');
        $this->assertFalse($offered(null), 'an account is required whatever the list says');
        $acls->save(self::PAGE, 'suggest', 'suggestions-closed');
        $this->assertFalse($offered(self::BOB));
        $acls->save(self::PAGE, 'suggest', self::CAROL);
        $this->assertFalse($offered(self::BOB));
        $this->assertTrue($offered(self::CAROL));
        $acls->save(self::PAGE, 'read', self::ALICE);
        $this->assertFalse($offered(self::CAROL), 'one must read to suggest');
    }

    public function testAPageClosesWhatTheWikiOpens(): void
    {
        $config = self::service(RuntimeConfig::class);
        $was = $config['default_suggest_acl'] ?? '';
        $config['default_suggest_acl'] = '+';
        try {
            self::service(AclService::class)->save(self::PAGE, 'suggest', 'suggestions-closed');
            self::actAs(self::BOB);
            $this->assertFalse(self::service(AclService::class)->maySuggest(self::PAGE));
        } finally {
            $config['default_suggest_acl'] = $was;
        }
    }

    public function testASuggestionChangesNothingAndIsReplacedByTheNextOne(): void
    {
        $before = $this->row(self::PAGE);
        $this->suggest(['content' => 'premier']);
        $this->suggest(['content' => 'second']);

        $this->assertSame($before['id'], $this->row(self::PAGE)['id']);
        $pending = self::service(Suggestions::class)->of(self::PAGE);
        $this->assertCount(1, $pending);
        $this->assertSame(['from' => 'depart', 'to' => 'second'], $pending[0]['fields']['content']);
        $this->assertSame(2, $pending[0]['version']);

        self::actAs(self::CAROL);
        $this->assertNull(self::service(Suggestions::class)->mine(self::PAGE));
        $this->assertSame(0, self::service(Suggestions::class)->countToDecideOn(self::PAGE));
        $this->assertSame([], $this->onThePage(self::service(Suggestions::class)->toDecide()));
        self::actAs(self::ALICE);
        $this->assertSame(1, self::service(Suggestions::class)->countToDecideOn(self::PAGE));
        $this->assertCount(1, $this->onThePage(self::service(Suggestions::class)->toDecide()));
    }

    public function testASuggestionThatChangesNothingIsNotStored(): void
    {
        $this->assertFalse($this->suggest([]));
        $this->assertSame([], self::service(Suggestions::class)->of(self::PAGE));
    }

    public function testSomebodyWithoutTheRightIsRefused(): void
    {
        self::service(AclService::class)->save(self::PAGE, 'suggest', self::CAROL);

        $this->expectExceptionMessage(_t('SUGGESTION_NOT_ALLOWED'));
        $this->suggest(['content' => 'refuse']);
    }

    public function testWithdrawingLeavesNothing(): void
    {
        $this->suggest(['content' => 'retire']);

        $this->assertTrue(self::service(Suggestions::class)->withdraw(self::PAGE));
        $this->assertFalse(self::service(Suggestions::class)->withdraw(self::PAGE));
        $this->assertSame([], $this->triples(Suggestions::PROPERTY, self::PAGE));
    }

    public function testKeepingOneFieldPublishesItInTheAuthorsName(): void
    {
        $this->suggest(['content' => 'texte de Bob', 'title' => 'Titre de Bob']);

        $this->assertSame(SuggestionReview::ACCEPTED, $this->decide(['title'], [], 'Merci !'));

        $stored = $this->stored(self::PAGE);
        $this->assertSame('Titre de Bob', $stored['title']);
        $this->assertSame('depart', $stored['content']);
        $row = $this->row(self::PAGE);
        $this->assertSame(self::BOB, $row['user']);
        $this->assertSame(self::ALICE, $row['owner']);
        $this->assertSame(
            _t('SUGGESTION_CREDIT', ['name' => self::BOB, 'reviewer' => self::ALICE]),
            self::service(ShareCredits::class)->author(self::PAGE, (int)$row['id'], (string)$row['user'])
        );
        $this->assertSame([], self::service(Suggestions::class)->of(self::PAGE));

        self::actAs(self::BOB);
        $closed = $this->onThePage(self::service(Suggestions::class)->myClosed())[0]['suggestion'];
        $this->assertSame([['title'], ['content'], 'Merci !', self::ALICE], [$closed['kept'], $closed['dropped'], $closed['message'], $closed['decided_by']]);
        $this->assertStringNotContainsString('texte de Bob', implode($this->triples(Suggestions::CLOSED_PROPERTY, self::PAGE)));
    }

    public function testTheReviewerMayCorrectTheText(): void
    {
        $this->suggest(['content' => 'texte de Bob']);

        $this->assertSame(SuggestionReview::ACCEPTED, $this->decide(['content'], ['texts' => ['content' => 'texte relu']]));

        $row = $this->row(self::PAGE);
        $this->assertSame('texte relu', $this->stored(self::PAGE)['content']);
        $this->assertSame(
            _t('SUGGESTION_CREDIT_CORRECTED', ['name' => self::BOB, 'reviewer' => self::ALICE]),
            self::service(ShareCredits::class)->author(self::PAGE, (int)$row['id'], (string)$row['user'])
        );
    }

    public function testNothingTickedIsARefusal(): void
    {
        $this->suggest(['content' => 'refuse']);
        $before = $this->row(self::PAGE)['id'];

        $this->assertSame(SuggestionReview::REFUSED, $this->decide([]));
        $this->assertSame($before, $this->row(self::PAGE)['id']);
        $this->assertSame(SuggestionReview::GONE, $this->decideOn('inconnue', 1, []));
    }

    public function testAnotherFieldChangedMeanwhileIsKept(): void
    {
        $this->suggest(['content' => 'texte de Bob']);
        $this->ownerWrites(['title' => 'Nouveau titre']);

        $this->assertSame(SuggestionReview::ACCEPTED, $this->decide(['content']));
        $this->assertSame(['texte de Bob', 'Nouveau titre'], [$this->stored(self::PAGE)['content'], $this->stored(self::PAGE)['title']]);
    }

    public function testTheSameFieldChangedMeanwhileIsAConflict(): void
    {
        $this->suggest(['content' => 'texte de Bob']);
        $this->ownerWrites(['content' => 'texte de la propriétaire']);

        self::actAs(self::ALICE);
        $suggestion = self::service(Suggestions::class)->of(self::PAGE)[0];
        $field = self::service(SuggestionReview::class)->show(self::PAGE, $suggestion)['fields'][0];
        $this->assertTrue($field['conflict']);
        $this->assertSame(['depart', 'texte de la propriétaire', 'texte de Bob'], [$field['from'], $field['current'], $field['to']]);
    }

    public function testAPageChangedSinceTheReviewWasShownPublishesNothing(): void
    {
        $this->suggest(['content' => 'texte de Bob']);
        self::actAs(self::ALICE);
        $shown = (int)$this->row(self::PAGE)['id'];
        $this->ownerWrites(['content' => 'entre deux']);

        $this->assertSame(SuggestionReview::CONFLICT, $this->decide(['content'], [], '', $shown));
        $this->assertSame('entre deux', $this->stored(self::PAGE)['content']);
        $this->assertCount(1, self::service(Suggestions::class)->of(self::PAGE));
    }

    public function testASuggestionChangedSinceItWasReadIsShownAgain(): void
    {
        $this->suggest(['content' => 'lu']);
        $read = self::service(Suggestions::class)->of(self::PAGE)[0];
        $this->suggest(['content' => 'change']);

        $this->assertSame(SuggestionReview::CHANGED, $this->decideOn($read['id'], $read['version'], ['content']));
        $this->assertSame('depart', $this->stored(self::PAGE)['content']);
    }

    public function testOnlySomebodyWhoWritesDecides(): void
    {
        $this->suggest(['content' => 'a moi de decider']);
        $suggestion = self::service(Suggestions::class)->of(self::PAGE)[0];
        self::actAs(self::BOB);

        $this->expectExceptionMessage(_t('SUGGESTIONS_NOT_ALLOWED'));
        self::service(SuggestionReview::class)->decide(self::PAGE, $suggestion['id'], 1, (int)$this->row(self::PAGE)['id'], ['content'], [], '');
    }

    public function testTheReviewEscapesWhatWasSuggested(): void
    {
        $this->suggest(['content' => '<script>alert(1)</script>']);
        self::actAs(self::ALICE);

        $field = self::service(SuggestionReview::class)->show(self::PAGE, self::service(Suggestions::class)->of(self::PAGE)[0])['fields'][0];

        $this->assertStringNotContainsString('<script', $field['diff']);
    }

    public function testALargeSuggestionGoesThroughTheTrash(): void
    {
        $large = str_repeat('0123456789', 30000);
        $this->suggest(['content' => $large]);
        self::actAs(self::ALICE);
        $this->assertTrue(self::service(Trash::class)->trash(self::PAGE));
        $this->assertSame([], $this->triples(Suggestions::PROPERTY, self::PAGE));

        $this->assertTrue(self::service(Trash::class)->restore(self::PAGE));
        self::service(TripleStore::class)->forget(self::PAGE, '');

        $this->assertSame($large, self::service(Suggestions::class)->of(self::PAGE)[0]['fields']['content']['to']);
    }

    public function testSuggestionsGoWithTheirAuthorsAccount(): void
    {
        $this->suggest(['content' => 'orphelin']);
        self::actAs(self::adminName());
        $bob = self::service(UserManager::class)->getOneByName(self::BOB);
        $this->assertNotNull($bob);
        self::service(UserOperationsService::class)->delete($bob);

        $this->assertSame([], $this->triples(Suggestions::PROPERTY, self::PAGE));
    }

    /** @param array<string, mixed> $changes */
    private function suggest(array $changes, string $by = self::BOB): bool
    {
        self::actAs($by);
        $page = self::service(PageManager::class)->getOne(self::PAGE, null, false, true) ?? [];

        return self::service(Suggestions::class)->save(self::PAGE, $page['body'], $changes + $page['body'], (int)$page['id']);
    }

    /** @param array<string, mixed> $changes */
    private function ownerWrites(array $changes): void
    {
        self::actAs(self::ALICE);
        $pages = self::service(PageManager::class);
        $this->assertSame(0, $pages->save(self::PAGE, $changes + ($pages->getOne(self::PAGE, null, false, true)['body'] ?? [])));
    }

    /**
     * @param list<string>         $ticked
     * @param array<string, mixed> $posted
     */
    private function decide(array $ticked, array $posted = [], string $message = '', ?int $revision = null): string
    {
        $suggestion = self::service(Suggestions::class)->of(self::PAGE)[0];

        return $this->decideOn($suggestion['id'], $suggestion['version'], $ticked, $posted, $message, $revision);
    }

    /**
     * @param list<string>         $ticked
     * @param array<string, mixed> $posted
     */
    private function decideOn(string $id, int $version, array $ticked, array $posted = [], string $message = '', ?int $revision = null): string
    {
        self::actAs(self::ALICE);

        return self::service(SuggestionReview::class)->decide(self::PAGE, $id, $version, $revision ?? (int)$this->row(self::PAGE)['id'], $ticked, $posted, $message);
    }

    /**
     * @param list<array<string, mixed>> $found
     *
     * @return list<array<string, mixed>>
     */
    private function onThePage(array $found): array
    {
        return array_values(array_filter($found, static fn (array $one): bool => $one['tag'] === self::PAGE));
    }
}
