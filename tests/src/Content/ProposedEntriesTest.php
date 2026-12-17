<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\CoversClass;
use YesWiki\Content\Exception\EntryValidationException;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\ProposedEntries;
use YesWiki\Content\Service\SuggestionReview;
use YesWiki\Content\Service\Trash;
use YesWiki\Identity\Service\ShareCredits;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Identity\Service\UserOperationsService;
use YesWiki\Kernel\Entity\Event;
use YesWiki\Kernel\Service\EventDispatcher;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Search\Service\SearchManager;
use YesWiki\Test\Core\SuggestionFixtures;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';
require_once 'tests/SuggestionFixtures.php';

/** A proposed entry exists only once somebody who may write its parent, or its form, accepts it. */
#[CoversClass(ProposedEntries::class)]
class ProposedEntriesTest extends YesWikiTestCase
{
    use SuggestionFixtures;

    private const PROJECTS = '999957';
    private const ACTIONS = '999958';

    private string $project = '';

    protected function setUp(): void
    {
        parent::setUp();
        self::actAs(self::adminName());
        $this->createPeople();
        $this->createForm(self::PROJECTS, [['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre']]);
        $this->project = $this->createEntry(self::PROJECTS, ['bf_titre' => 'Suggest test project']);
        $this->createForm(self::ACTIONS, $this->actionFields(), ['create_access' => '@admins', 'propose_access' => '+']);
        self::service(PageManager::class)->setOwner((string)$this->form()['tag'], self::CAROL);
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        parent::tearDown();
    }

    public function testAProposalWaitsOnItsParentAndExistsNowhere(): void
    {
        $this->assertSame($this->project, $this->propose());

        $this->assertSame([], self::service(SearchManager::class)->search(['formsIds' => [self::ACTIONS]]));
        $this->assertSame([], $this->row('suggest-test-action'));
        $this->assertCount(1, $this->triples(ProposedEntries::PROPERTY, $this->project));
        $counts = [];
        foreach ([self::ALICE, self::BOB, self::CAROL, null] as $person) {
            self::actAs($person);
            $counts[] = [count($this->ours($this->proposals()->toDecide())), count($this->proposals()->mine())];
        }
        $this->assertSame([[1, 0], [0, 1], [0, 0], [0, 0]], $counts);
    }

    public function testAcceptingCreatesTheEntryOfWhoeverProposedIt(): void
    {
        $heard = [];
        $events = self::service(EventDispatcher::class);
        foreach (['entry.proposed', 'entry.proposal-accepted', 'entry.created'] as $name) {
            $listener = static function (Event $event) use (&$heard, $name): void {
                $heard[] = $name;
            };
            $events->addListener($name, $listener);
            $listeners[$name] = $listener;
        }
        try {
            $this->propose(['bf_note' => 'à relire']);
            $this->assertSame(['entry.proposed'], $heard);
            $tag = $this->accept();
        } finally {
            foreach ($listeners as $name => $listener) {
                $events->removeListener($name, $listener);
            }
        }

        $row = $this->row($tag);
        $stored = $this->stored($tag);
        $this->assertSame([self::BOB, self::BOB, 'entry'], [$row['owner'], $row['user'], $row['type']]);
        $this->assertSame(['Suggest test action', 'à relire', $this->project, self::ACTIONS], [$stored['title'], $stored['bf_note'], $stored['bf_projet'], $stored['form_id']]);
        $this->assertArrayNotHasKey('review_message', $stored);
        $this->assertSame(
            _t('SUGGESTION_CREDIT', ['name' => self::BOB, 'reviewer' => self::ALICE]),
            self::service(ShareCredits::class)->author($tag, (int)$row['id'], (string)$row['user'])
        );
        $this->assertCount(1, self::service(SearchManager::class)->search(['formsIds' => [self::ACTIONS]]));
        $this->assertEqualsCanonicalizing(['entry.proposed', 'entry.proposal-accepted', 'entry.created'], $heard);
        $this->assertSame([], $this->triples(ProposedEntries::PROPERTY, $this->project));

        self::actAs(self::BOB);
        $closed = $this->proposals()->myClosed()[0];
        $this->assertSame([$tag, 'Bravo', false, self::ALICE], [$closed['entry'], $closed['message'], $closed['corrected'], $closed['decided_by']]);
        $this->assertStringNotContainsString('à relire', implode($this->triples(ProposedEntries::CLOSED_PROPERTY, $this->project)));
    }

    public function testTheReviewerCorrectsAndFillsWhatOnlyTheyMay(): void
    {
        $this->propose(['bf_note' => 'brouillon', 'bf_statut' => 'force']);
        $this->assertArrayNotHasKey('bf_statut', $this->proposals()->mine()[0]['data']);

        $tag = $this->accept(['bf_note' => 'corrigé', 'bf_statut' => 'validé'], self::adminName());

        $this->assertSame(['corrigé', 'validé'], [$this->stored($tag)['bf_note'], $this->stored($tag)['bf_statut']]);
        self::actAs(self::BOB);
        $this->assertTrue($this->proposals()->myClosed()[0]['corrected']);
    }

    public function testAFieldTheReviewerMayNotEditKeepsWhatWasSent(): void
    {
        $fields = $this->actionFields();
        $fields[] = ['type' => 'texte', 'name' => 'bf_bob', 'label' => 'De Bob', 'write_access' => self::BOB];
        $this->changeForm($fields);
        $this->propose(['bf_bob' => 'valeur de Bob']);

        self::actAs(self::ALICE);
        $this->assertSame(['De Bob'], $this->proposals()->lockedLabels($this->form(), $this->ours($this->proposals()->toDecide())[0]['data']));
        $tag = $this->accept(['bf_bob' => 'force']);

        $this->assertSame('valeur de Bob', $this->stored($tag)['bf_bob']);
    }

    public function testWithoutAParentTheFormDecides(): void
    {
        $this->assertSame($this->form()['tag'], $this->propose(['bf_projet' => '']));

        self::actAs(self::ALICE);
        $this->assertSame([], $this->ours($this->proposals()->toDecide()));
        $tag = $this->accept([], self::adminName());
        $this->assertSame(self::BOB, $this->row($tag)['owner']);
    }

    public function testARenamedFormStillDecides(): void
    {
        $this->propose(['bf_projet' => '']);
        self::actAs(self::adminName());
        $new = self::service(FormManager::class)->renameTag(self::ACTIONS, 'SuggestTestRenamedForm');

        $this->assertSame($new, $this->ours($this->proposals()->toDecide())[0]['resource']);
        $this->tags[] = $this->accept([], self::adminName());
        $this->assertSame([], $this->ours($this->proposals()->pending()));
    }

    public function testAParentThatIsNotOneIsRefused(): void
    {
        $this->createPage('SuggestTestNotAProject', ['content' => 'page']);
        $private = $this->createEntry(self::PROJECTS, ['bf_titre' => 'Suggest test private']);
        self::service(\YesWiki\Identity\Service\AclService::class)->save($private, 'read', self::ALICE);

        foreach (['PageInexistanteSuggestTest', 'SuggestTestNotAProject', $private] as $parent) {
            try {
                $this->propose(['bf_projet' => $parent]);
                $this->fail($parent . ' was accepted');
            } catch (EntryValidationException $refused) {
                $this->assertSame(_t('PROPOSAL_PARENT_REFUSED', ['field' => 'Projet']), $refused->getMessage());
            }
        }
        $this->assertSame([], $this->proposals()->mine());
    }

    public function testTwoProposalsWithOneTitleGetTwoTags(): void
    {
        $this->propose();
        $this->propose();
        self::actAs(self::BOB);
        $this->assertCount(2, $this->proposals()->mine());

        $first = $this->accept();
        $second = $this->accept();

        $this->assertNotSame($first, $second);
        $this->assertSame([self::BOB, self::BOB], [$this->row($first)['owner'], $this->row($second)['owner']]);
    }

    public function testRefusingLeavesNothingBehind(): void
    {
        $this->propose();
        $id = $this->proposals()->mine()[0]['id'];
        self::actAs(self::ALICE);

        $this->assertSame(SuggestionReview::REFUSED, $this->proposals()->refuse($id, 1, 'Pas cette fois'));

        $this->assertSame([], $this->row('suggest-test-action'));
        $this->assertSame([], $this->triples(ProposedEntries::PROPERTY, $this->project));
        $this->assertSame(SuggestionReview::GONE, $this->proposals()->accept($id, 1, [], ''));
        self::actAs(self::BOB);
        $this->assertSame(['', 'Pas cette fois'], [$this->proposals()->myClosed()[0]['entry'], $this->proposals()->myClosed()[0]['message']]);
    }

    public function testOnesOwnProposalIsChangedThenWithdrawn(): void
    {
        $this->propose();
        $id = $this->proposals()->mine()[0]['id'];
        $this->proposals()->save($this->form(), ['bf_titre' => 'Suggest test changed', 'bf_projet' => ''], $id);

        $mine = $this->proposals()->mine();
        $this->assertSame([1, 2, 'Suggest test changed', $this->form()['tag']], [count($mine), $mine[0]['version'], $mine[0]['title'], $mine[0]['resource']]);
        self::actAs(self::adminName());
        $this->assertSame(SuggestionReview::CHANGED, $this->proposals()->accept($id, 1, [], ''));
        self::actAs(self::CAROL);
        $this->assertFalse($this->proposals()->withdraw($id));
        self::actAs(self::BOB);
        $this->assertTrue($this->proposals()->withdraw($id));
        $this->assertSame([], $this->proposals()->mine());
    }

    public function testSomebodyElsesProposalCannotBeChangedNorDecided(): void
    {
        $this->propose();
        $id = $this->proposals()->mine()[0]['id'];
        self::actAs(self::CAROL);
        try {
            $this->proposals()->save($this->form(), ['bf_titre' => 'Suggest test stolen'], $id);
            $this->fail('changed');
        } catch (EntryValidationException $refused) {
            $this->assertSame(_t('PROPOSAL_GONE'), $refused->getMessage());
        }

        $this->expectExceptionMessage(_t('PROPOSAL_NOT_ALLOWED'));
        $this->proposals()->accept($id, 1, [], '');
    }

    public function testTheRequiredFieldsAreCheckedWhenProposingAndWhenAccepting(): void
    {
        try {
            $this->propose(['bf_titre' => '']);
            $this->fail('a proposal without a title');
        } catch (EntryValidationException) {
            $this->assertSame([], $this->proposals()->mine());
        }
        $this->propose();
        $fields = $this->actionFields();
        $fields[2]['required'] = '1';
        $this->changeForm($fields);

        try {
            $this->accept();
            $this->fail('accepted without the new required field');
        } catch (EntryValidationException $refused) {
            $this->assertStringContainsString('Note', $refused->getMessage());
        }
        $this->assertSame('remplie', $this->stored($this->accept(['bf_note' => 'remplie']))['bf_note']);
    }

    public function testTheLimitsOfTheFormAreCheckedTwice(): void
    {
        $this->propose();
        $this->propose();
        $this->changeForm($this->actionFields(), ['max_entries' => '1']);
        $this->accept();

        foreach ([fn () => $this->accept(), fn () => $this->propose()] as $late) {
            try {
                $late();
                $this->fail('over the limit');
            } catch (EntryValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->changeForm($this->actionFields(), ['max_entries' => '', 'only_one_entry' => 'Y']);
        $this->expectExceptionMessage(_t('PROPOSAL_ONLY_ONE_ENTRY', ['name' => self::BOB]));
        $this->accept();
    }

    public function testAProposalFollowsItsParentThroughTheTrash(): void
    {
        $this->propose();
        self::actAs(self::adminName());
        $trash = self::service(Trash::class);
        $trash->trash($this->project);
        $this->assertSame([], $this->ours($this->proposals()->pending()));

        $trash->restore($this->project);
        $this->assertCount(1, $this->ours($this->proposals()->pending()));

        self::service(PageManager::class)->deleteOrphaned($this->project);
        $this->assertSame([], $this->triples(ProposedEntries::PROPERTY, $this->project));
    }

    public function testAnErasedFormsProposalsArePurged(): void
    {
        $this->propose();
        self::actAs(self::adminName());
        self::service(FormManager::class)->delete(self::ACTIONS);
        $this->assertSame([], $this->ours($this->proposals()->pending()));

        $db = self::service(\YesWiki\Kernel\Service\DbService::class);
        $inTheTrash = array_filter($this->triples(PageManager::TRASH_PROPERTY), static fn (string $value): bool => str_contains($value, '"type":"form"') || str_contains($value, ProposedEntries::PROPERTY));
        $this->proposals()->purge();

        $this->assertCount($inTheTrash === [] ? 0 : 1, $this->triples(ProposedEntries::PROPERTY, $this->project), $db->prefixTable('triples'));
    }

    public function testOldDecisionsArePurged(): void
    {
        $this->propose();
        $this->accept();
        $value = $this->triples(ProposedEntries::CLOSED_PROPERTY, $this->project)[0];
        $old = (string)json_encode(['decided' => time() - 91 * 86400] + json_decode($value, true));
        self::service(TripleStore::class)->update($this->project, ProposedEntries::CLOSED_PROPERTY, $value, $old, '', '');

        $this->proposals()->purge();

        $this->assertSame([], $this->triples(ProposedEntries::CLOSED_PROPERTY, $this->project));
    }

    public function testProposalsGoWithTheirAuthorsAccount(): void
    {
        $this->propose();
        self::actAs(self::adminName());
        $bob = self::service(UserManager::class)->getOneByName(self::BOB);
        $this->assertNotNull($bob);
        self::service(UserOperationsService::class)->delete($bob);

        $this->assertSame([], $this->triples(ProposedEntries::PROPERTY, $this->project));
    }

    public function testTheChosenParentFieldFollowsItsRename(): void
    {
        $fields = [...$this->actionFields(), ['type' => 'listefiche', 'linked_object' => self::PROJECTS, 'name' => 'bf_autre', 'label' => 'Autre', 'handle' => 'autre1']];
        $this->changeForm($fields, ['propose_parent_field' => 'bf_autre']);
        $this->assertSame($this->project, $this->propose(['bf_projet' => '', 'bf_autre' => $this->project]));

        $fields[4]['name'] = 'bf_second';
        $this->changeForm($fields, ['propose_parent_field' => 'bf_autre']);

        $this->assertSame('bf_second', $this->form()['propose_parent_field']);
    }

    /** @return list<array<string, mixed>> */
    private function actionFields(): array
    {
        return [
            ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre', 'required' => '1'],
            ['type' => 'listefiche', 'linked_object' => self::PROJECTS, 'name' => 'bf_projet', 'label' => 'Projet'],
            ['type' => 'textelong', 'name' => 'bf_note', 'label' => 'Note'],
            ['type' => 'texte', 'name' => 'bf_statut', 'label' => 'Statut', 'write_access' => '@admins'],
        ];
    }

    private function proposals(): ProposedEntries
    {
        return self::service(ProposedEntries::class);
    }

    /** @return array<string, mixed> */
    private function form(): array
    {
        return self::service(FormManager::class)->getOne(self::ACTIONS) ?? [];
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed>       $properties
     */
    private function changeForm(array $fields, array $properties = []): void
    {
        self::actAs(self::adminName());
        self::service(FormManager::class)->update($properties + ['id' => self::ACTIONS, 'label' => 'Suggest test form', 'template' => (string)json_encode($fields), 'entry_title_template' => '{{bf_titre}}', 'create_access' => '@admins', 'propose_access' => '+']);
    }

    /** @param array<string, mixed> $values */
    private function propose(array $values = []): string
    {
        self::actAs(self::BOB);

        return $this->proposals()->save($this->form(), $values + ['bf_titre' => 'Suggest test action', 'bf_projet' => $this->project]);
    }

    /**
     * Accepts the oldest proposal of the test's form and returns the entry's tag.
     *
     * @param array<string, mixed> $posted
     */
    private function accept(array $posted = [], string $by = self::ALICE): string
    {
        self::actAs($by);
        $proposal = $this->ours($this->proposals()->toDecide())[0];
        $this->assertSame(SuggestionReview::ACCEPTED, $this->proposals()->accept($proposal['id'], $proposal['version'], $posted, 'Bravo'));
        $tag = (string)($this->proposals()->closed($proposal['id'])['entry'] ?? '');
        $this->assertTrue(self::service(EntryManager::class)->isEntry($tag));
        $this->tags[] = $tag;

        return $tag;
    }

    /**
     * @param list<array<string, mixed>> $found
     *
     * @return list<array<string, mixed>>
     */
    private function ours(array $found): array
    {
        return array_values(array_filter($found, static fn (array $one): bool => $one['form'] === self::ACTIONS));
    }
}
