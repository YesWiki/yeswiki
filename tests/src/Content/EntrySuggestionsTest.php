<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Content\Field\BazarField;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\EntrySuggestions;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\ListManager;
use YesWiki\Content\Service\SuggestedFields;
use YesWiki\Content\Service\SuggestionReview;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Identity\Service\AclService;
use YesWiki\Test\Core\SuggestionFixtures;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';
require_once 'tests/SuggestionFixtures.php';

/** On an entry, each field is written, suggested or closed on its own. */
#[CoversClass(EntrySuggestions::class)]
#[CoversClass(SuggestedFields::class)]
class EntrySuggestionsTest extends YesWikiTestCase
{
    use SuggestionFixtures;

    private const FORM = '999951';
    private const LINKED_FORM = '999952';
    private const LIST = 'SuggestTestList';

    private string $tag = '';
    private string $linked = '';

    protected function setUp(): void
    {
        parent::setUp();
        self::actAs(self::adminName());
        $this->createPeople();
        self::service(ListManager::class)->create('Suggest test list', [['id' => 'a', 'label' => 'Choix A'], ['id' => 'b', 'label' => 'Choix B'], ['id' => 'c', 'label' => 'Choix C']], self::LIST);
        $this->tags[] = self::LIST;
        $this->createForm(self::LINKED_FORM, [['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Nom']]);
        $this->linked = $this->createEntry(self::LINKED_FORM, ['bf_titre' => 'Suggest test linked']);
        $this->createForm(self::FORM, [
            ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre'],
            ['type' => 'texte', 'name' => 'bf_tel', 'label' => 'Téléphone'],
            ['type' => 'texte', 'name' => 'bf_statut', 'label' => 'Statut', 'write_access' => '@admins', 'suggest_access' => '+'],
            ['type' => 'texte', 'name' => 'bf_ferme', 'label' => 'Fermé', 'write_access' => '@admins'],
            ['type' => 'texte', 'name' => 'bf_cache', 'label' => 'Caché', 'read_access' => '@admins', 'write_access' => '@admins', 'suggest_access' => '+'],
            ['type' => 'checkbox', 'linked_object' => self::LIST, 'name' => 'bf_choix', 'label' => 'Choix'],
            ['type' => 'jour', 'name' => 'bf_jour', 'label' => 'Jour'],
            ['type' => 'map', 'name' => 'bf_latitude', 'label' => 'bf_longitude'],
            ['type' => 'listefiche', 'linked_object' => self::LINKED_FORM, 'name' => 'bf_lien', 'label' => 'Lien'],
            ['type' => 'mot_de_passe', 'name' => 'bf_secret', 'label' => 'Secret'],
        ]);
        $this->tag = $this->createEntry(self::FORM, ['bf_titre' => 'Suggest test entry', 'bf_tel' => '01', 'bf_statut' => 'brouillon', 'bf_ferme' => 'x', 'bf_cache' => 'y']);
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        parent::tearDown();
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> the spec's table: the person, the field, what they may do */
    public static function rights(): iterable
    {
        yield 'writes the entry, ordinary field' => [self::ALICE, 'bf_tel', 'write'];
        yield 'writes the entry, field open to suggestions' => [self::ALICE, 'bf_statut', 'suggest'];
        yield 'writes the entry, closed field' => [self::ALICE, 'bf_ferme', 'nothing'];
        yield 'suggests, ordinary field' => [self::BOB, 'bf_tel', 'suggest'];
        yield 'suggests, field open to suggestions' => [self::BOB, 'bf_statut', 'suggest'];
        yield 'suggests, closed field' => [self::BOB, 'bf_ferme', 'nothing'];
        yield 'suggests, hidden field' => [self::BOB, 'bf_cache', 'nothing'];
        yield 'neither, ordinary field' => [self::CAROL, 'bf_tel', 'nothing'];
        yield 'neither, field open to suggestions' => [self::CAROL, 'bf_statut', 'nothing'];
        yield 'neither, closed field' => [self::CAROL, 'bf_ferme', 'nothing'];
        yield 'a password never waits' => [self::BOB, 'bf_secret', 'nothing'];
    }

    #[DataProvider('rights')]
    public function testWhatAPersonMayDoOnAField(string $person, string $name, string $expected): void
    {
        self::service(AclService::class)->save($this->tag, 'suggest', self::BOB);
        self::actAs($person);
        $field = $this->field($name);
        $writes = self::service(AclService::class)->hasAccess('write', $this->tag) && $field->canEdit(['tag' => $this->tag]);

        $this->assertSame($expected, $writes ? 'write' : ($field->canSuggest(['tag' => $this->tag]) ? 'suggest' : 'nothing'));
    }

    public function testAnUntouchedFormSuggestsNothing(): void
    {
        self::actAs(self::ALICE);
        $fields = self::service(EntrySuggestions::class)->fields($this->tag, $this->form());
        $this->assertSame(['bf_statut'], array_keys($fields));

        $changes = self::service(EntrySuggestions::class)->changes($this->tag, $fields, ['bf_statut' => 'brouillon', 'bf_tel' => '02'], 0);

        $this->assertSame([], $changes);
        $this->assertSame('', self::service(EntrySuggestions::class)->send($this->tag, $fields, $changes, 0));
        $this->assertSame([], $this->triples(Suggestions::PROPERTY, $this->tag));
    }

    public function testAHiddenFieldPostedByHandIsIgnored(): void
    {
        $this->suggest(['bf_tel' => '03', 'bf_cache' => 'force', 'bf_ferme' => 'force']);

        $this->assertSame(['bf_tel'], array_keys(self::service(Suggestions::class)->of($this->tag)[0]['fields']));
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function values(): iterable
    {
        yield 'a checkbox list' => [['bf_choix' => ['a' => '1', 'c' => '1'], 'bf_choix_fromForm' => '1']];
        yield 'a date' => [['bf_jour' => '2026-12-24', 'bf_jour_allday' => '1']];
        yield 'a date and time' => [['bf_jour' => '2026-12-24', 'bf_jour_allday' => '0', 'bf_jour_hour' => '18', 'bf_jour_minutes' => '30']];
        yield 'a place' => [['bf_latitude' => ['latitude' => '46.5', 'longitude' => '3.25', 'geometries' => '']]];
        yield 'a linked entry' => [['bf_lien' => '%linked%']];
    }

    /** @param array<string, mixed> $posted */
    #[DataProvider('values')]
    public function testAnAcceptedValueIsStoredAsADirectEditWould(array $posted): void
    {
        $posted = array_map(fn (mixed $value): mixed => $value === '%linked%' ? $this->linked : $value, $posted);
        self::actAs(self::adminName());
        $direct = $this->createEntry(self::FORM, ['bf_titre' => 'Suggest test direct'] + $posted);

        $this->suggest($posted);
        $this->assertNotSame([], $names = array_keys(self::service(Suggestions::class)->of($this->tag)[0]['fields']));
        $this->assertSame(SuggestionReview::ACCEPTED, $this->decide($names));

        foreach ($names as $name) {
            $this->assertEquals($this->stored($direct)[$name] ?? null, $this->stored($this->tag)[$name] ?? null, $name);
        }
        $this->assertSame(self::BOB, $this->row($this->tag)['user']);
    }

    public function testAFieldTheReviewerMayNotWriteStaysPending(): void
    {
        $this->suggest(['bf_tel' => '04', 'bf_statut' => 'public']);

        $this->assertSame(SuggestionReview::ACCEPTED, $this->decide(['bf_tel', 'bf_statut']));
        $this->assertSame(['04', 'brouillon'], [$this->stored($this->tag)['bf_tel'], $this->stored($this->tag)['bf_statut']]);
        $this->assertSame(['bf_statut'], array_keys(self::service(Suggestions::class)->of($this->tag)[0]['fields']));

        $this->assertSame(SuggestionReview::ACCEPTED, $this->decide(['bf_statut'], [], self::adminName()));
        $this->assertSame('public', $this->stored($this->tag)['bf_statut']);
        $this->assertSame([], self::service(Suggestions::class)->of($this->tag));
    }

    public function testTheReviewersValueIsTheOnePublished(): void
    {
        $this->suggest(['bf_tel' => '05']);

        $this->assertSame(SuggestionReview::ACCEPTED, $this->decide(['bf_tel'], ['bf_tel' => '06']));

        $this->assertSame('06', $this->stored($this->tag)['bf_tel']);
    }

    public function testAFieldTheFormLostCannotBePublished(): void
    {
        $this->suggest(['bf_tel' => '07']);
        self::actAs(self::adminName());
        $fields = [['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre']];
        self::service(FormManager::class)->update(['id' => self::FORM, 'label' => 'Suggest test form', 'template' => (string)json_encode($fields), 'entry_title_template' => '{{bf_titre}}']);

        self::actAs(self::ALICE);
        $shown = self::service(SuggestionReview::class)->show($this->tag, self::service(Suggestions::class)->of($this->tag)[0]);
        $this->assertTrue($shown['fields'][0]['gone']);
        $this->assertTrue($shown['decidable'], 'it can still be refused');
    }

    public function testTheFormsListIsStampedOnItsEntries(): void
    {
        self::actAs(self::adminName());
        $this->createForm('999953', [['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre']], ['entry_suggest_access' => '+', 'entry_write_access' => '@admins']);
        $tag = (string)self::service(EntryManager::class)->create('999953', ['bf_titre' => 'Suggest test stamped', 'antispam' => 1])['tag'];
        $this->tags[] = $tag;

        self::actAs(self::BOB);
        $this->assertTrue(self::service(Suggestions::class)->offeredOn($tag));
    }

    /** @return array<string, mixed> */
    private function form(): array
    {
        return self::service(FormManager::class)->getOne(self::FORM) ?? [];
    }

    private function field(string $name): BazarField
    {
        foreach ($this->form()['prepared'] as $field) {
            if ($field instanceof BazarField && $field->getPropertyName() === $name) {
                return $field;
            }
        }
        $this->fail('no field ' . $name);
    }

    /** @param array<string, mixed> $posted */
    private function suggest(array $posted): void
    {
        self::actAs(self::BOB);
        $entries = self::service(EntrySuggestions::class);
        $fields = $entries->fields($this->tag, $this->form());
        $base = (int)$this->row($this->tag)['id'];
        $entries->send($this->tag, $fields, $entries->changes($this->tag, $fields, $posted, $base), $base);
    }

    /**
     * @param list<string>         $ticked
     * @param array<string, mixed> $posted
     */
    private function decide(array $ticked, array $posted = [], string $by = self::ALICE): string
    {
        self::actAs($by);
        $suggestion = self::service(Suggestions::class)->of($this->tag)[0];

        return self::service(SuggestionReview::class)->decide($this->tag, $suggestion['id'], $suggestion['version'], (int)$this->row($this->tag)['id'], $ticked, $posted, '');
    }
}
