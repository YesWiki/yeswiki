<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use YesWiki\Content\Api\EntryApiController;
use YesWiki\Content\Controller\EntryController;
use YesWiki\Content\Field\LinkedEntryField;
use YesWiki\Content\Service\CSVManager;
use YesWiki\Content\Service\EntryCreation;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\FormOverview;
use YesWiki\Test\Core\SuggestionFixtures;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';
require_once 'tests/SuggestionFixtures.php';

/** A form says who adds entries to it, and who only proposes them. */
#[CoversClass(EntryCreation::class)]
class EntryCreationTest extends YesWikiTestCase
{
    use SuggestionFixtures;

    private const FORM = '999955';
    private const PARENT = '999956';

    private const FIELDS = [['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre']];

    protected function setUp(): void
    {
        parent::setUp();
        self::actAs(self::adminName());
        $this->createPeople();
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        parent::tearDown();
    }

    public function testWithoutAListEverybodyCreatesAsBefore(): void
    {
        $form = $this->createForm(self::FORM, self::FIELDS);
        $this->assertArrayNotHasKey('create_access', $form);

        self::actAs(null);

        $this->assertTrue(self::service(EntryCreation::class)->isOpenTo($form));
        $this->assertStringContainsString('name="bf_titre"', $this->screen());
        self::service(EntryCreation::class)->denyUnlessOpen(self::FORM);
    }

    public function testAListClosesTheButtonTheScreenAndTheApi(): void
    {
        $form = $this->createForm(self::FORM, self::FIELDS, ['create_access' => self::ALICE]);
        $can = fn (): array => [
            self::service(EntryCreation::class)->isOpenTo($form),
            self::service(FormOverview::class)->one($form)['canCreateContent'],
            str_contains($this->screen(), 'name="bf_titre"'),
            str_contains(self::service(EntryController::class)->selectForm([self::FORM]), 'id=' . self::FORM),
            !str_contains($this->screen(), htmlspecialchars(_t('ENTRY_CREATION_REFUSED'), ENT_NOQUOTES)),
        ];

        foreach ([[self::ALICE, true], [self::adminName(), true], [self::BOB, false], [null, false]] as [$person, $expected]) {
            self::actAs($person);
            $this->assertSame(array_fill(0, 5, $expected), $can(), $person ?? 'a visitor');
        }

        self::actAs(self::BOB);
        $this->expectException(AccessDeniedHttpException::class);
        self::service(EntryApiController::class)->createEntry(self::FORM);
    }

    public function testAnImportDoesNotAsk(): void
    {
        $this->createForm(self::FORM, self::FIELDS, ['create_access' => self::ALICE]);
        self::actAs(null);

        $tag = (string)self::service(CSVManager::class)->importOne(self::FORM, ['bf_titre' => 'Suggest test imported', 'antispam' => 1]);
        $this->tags[] = $tag;

        $this->assertSame('Suggest test imported', $this->stored($tag)['title'] ?? null);
    }

    public function testTheListIsCopiedWithTheForm(): void
    {
        $this->createForm(self::FORM, self::FIELDS, ['create_access' => self::ALICE, 'propose_access' => '+', 'propose_parent_field' => 'bf_x']);
        $forms = self::service(FormManager::class);
        $before = array_column($forms->getAll(), 'id');
        $forms->clone(self::FORM);

        $copies = array_values(array_filter($forms->getAll(), static fn (array $form): bool => !in_array($form['id'], $before)));
        $this->assertCount(1, $copies);
        $this->formIds[] = (string)$copies[0]['id'];
        $this->assertSame([self::ALICE, '+', 'bf_x'], [$copies[0]['create_access'], $copies[0]['propose_access'], $copies[0]['propose_parent_field']]);
    }

    public function testWhoMayPropose(): void
    {
        $form = $this->createForm(self::FORM, self::FIELDS, ['create_access' => self::ALICE, 'propose_access' => '*']);
        $creation = self::service(EntryCreation::class);
        $may = function (?string $person, array $with = []) use ($creation, $form): bool {
            self::actAs($person);

            return $creation->mayPropose($with + $form);
        };

        $this->assertTrue($may(self::BOB));
        $this->assertFalse($may(self::ALICE), 'whoever creates does not propose');
        $this->assertFalse($may(null), 'an account is required whatever the list says');
        $this->assertFalse($may(self::BOB, ['propose_access' => '']));
        $this->assertFalse($may(self::BOB, ['propose_access' => 'suggestions-closed']));
        $this->assertFalse($may(self::BOB, ['propose_access' => self::CAROL]));
        $this->assertFalse($may(self::BOB, ['entry_creates_user' => ['name_field' => 'bf_titre']]), 'a password would wait with the proposal');
        $this->assertFalse($may(self::BOB, ['create_access' => '']), 'everybody creates already');
    }

    public function testAFormThatCreatesAccountsWarnsWhenItAsksForOne(): void
    {
        $creation = self::service(EntryCreation::class);
        $accounts = ['entry_creates_user' => ['name_field' => 'bf_titre']];

        $this->assertTrue($creation->shutsNewcomersOut($accounts + ['create_access' => '+']));
        $this->assertFalse($creation->shutsNewcomersOut($accounts + ['create_access' => '*']));
        $this->assertFalse($creation->shutsNewcomersOut($accounts));
        $this->assertFalse($creation->shutsNewcomersOut(['create_access' => '+']));
    }

    public function testTheButtonOfALinkedListFollowsTheRights(): void
    {
        $this->createForm(self::FORM, self::FIELDS, ['create_access' => self::ALICE, 'propose_access' => self::BOB]);
        $parentForm = $this->createForm(self::PARENT, [...self::FIELDS, ['type' => 'listefiches', 'name' => self::FORM, 'label' => 'Actions', 'id' => self::FORM, 'btn_label_add' => 'Ajouter une action', 'type_link' => 'bf_projet']]);
        $parent = $this->createEntry(self::PARENT, ['bf_titre' => 'Suggest test parent']);
        $field = array_values(array_filter($parentForm['prepared'], static fn (object $one): bool => $one instanceof LinkedEntryField))[0] ?? null;
        $this->assertNotNull($field);
        $entry = self::service(EntryManager::class)->getOne($parent) ?? [];
        $options = new \ReflectionMethod($field, 'getTwigOptions');
        (new \ReflectionProperty($field, 'addEntryBtnLabel'))->setValue($field, 'Ajouter une action');
        (new \ReflectionProperty(\YesWiki\Content\Field\BazarField::class, 'name'))->setValue($field, self::FORM);

        $labels = [];
        foreach ([self::ALICE, self::BOB, self::CAROL] as $person) {
            self::actAs($person);
            $labels[] = $options->invoke($field, $entry)['addEntryBtnLabel'];
        }

        $this->assertSame(['Ajouter une action', _t('ENTRY_PROPOSE'), ''], $labels);
    }

    private function screen(): string
    {
        return self::service(EntryController::class)->create(self::FORM);
    }
}
