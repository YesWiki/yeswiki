<?php

namespace YesWiki\Test\Render;

use YesWiki\Content\Entity\FieldRole;
use YesWiki\Content\Service\FormManager;
use YesWiki\Render\Entity\Presentation;
use YesWiki\Render\Service\PresentationCatalog;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A list template declares itself in its own header, and the form screen offers the ones a form can draw. */
class PresentationCatalogTest extends YesWikiTestCase
{
    private const CUSTOM_DIR = PresentationCatalog::CUSTOM_PREFIX . 'presentations';
    private const WITH_HEADER = self::CUSTOM_DIR . '/zz-probe-gallery.twig';
    private const BARE = self::CUSTOM_DIR . '/zz-probe-bare.twig';

    private static ?string $plainFormId = null;
    private static ?string $richFormId = null;

    public static function tearDownAfterClass(): void
    {
        $formManager = self::getWiki()->services->get(FormManager::class);
        foreach ([self::$plainFormId, self::$richFormId] as $id) {
            if ($id !== null) {
                $formManager->delete($id);
            }
        }
        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        @unlink(self::WITH_HEADER);
        @unlink(self::BARE);
        $this->getWiki()->services->get(\YesWiki\Render\Service\TemplateOverrides::class)->delete('core/presentations/zz-probe-saved.twig');
        parent::tearDown();
    }

    /** @param array<string, string> $extensions the active extensions the catalog sees, none by default so only core's own shapes are counted */
    private function catalog(array $extensions = []): PresentationCatalog
    {
        $registry = new \YesWiki\Kernel\Service\ExtensionRegistry();
        $registry->bind($extensions);

        return new PresentationCatalog(
            $this->getWiki()->services->get(\YesWiki\Files\Service\ProgramFiles::class),
            $this->getWiki()->services->get(\YesWiki\Files\Service\Storage::class),
            $this->getWiki()->services->get(\YesWiki\Content\Service\FieldRoleResolver::class),
            $registry,
            $this->getWiki()->services->get(\YesWiki\Render\Service\TemplateOverrides::class),
        );
    }

    public function testAnActiveExtensionsTemplateIsOfferedAndAnInactiveOnesIsNot(): void
    {
        $names = fn (PresentationCatalog $catalog): array => array_map(fn ($p) => $p->name, $catalog->all());

        $this->assertNotContains('links-example', $names($this->catalog()));
        $withExtension = $this->catalog(['helloworld' => YESWIKI_PROGRAM_DIR . '/extensions/helloworld/']);
        $this->assertContains('links-example', $names($withExtension));
        $this->assertTrue($withExtension->isCustomServer('links-example'), 'a template in an extension\'s presentations/ is drawn on the server');
        $this->assertSame('Liens (exemple)', $withExtension->get('links-example')?->label);
    }

    public function testTheShippedTemplatesAreListedAsTheirHeadersSay(): void
    {
        $byName = [];
        foreach ($this->catalog()->all() as $presentation) {
            $byName[$presentation->name] = $presentation;
        }

        $expected = [
            'card' => ['card', [], true],
            'list' => ['list', [], true],
            'table' => ['table', [], true],
            'timeline' => ['calendar', [FieldRole::START_DATE], true],
            'calendar' => ['calendar', [FieldRole::START_DATE], false],
            'map' => ['map', [FieldRole::GEOLOCATION], false],
            'map-and-table' => ['map', [FieldRole::GEOLOCATION], false],
        ];
        foreach ($expected as $name => [$category, $requires, $shared]) {
            $this->assertArrayHasKey($name, $byName, "{$name} is not in the catalog");
            $this->assertSame($category, $byName[$name]->category, "{$name} is in the wrong category");
            $this->assertSame($requires, $byName[$name]->requires, "{$name} requires the wrong roles");
            $this->assertSame($shared, $byName[$name]->shared, "{$name} is (not) a shared shape");
            $this->assertFalse($byName[$name]->custom);
        }
        $this->assertSame(_t('PRESENTATION_MAP_AND_TABLE'), $byName['map-and-table']->label, 'the label is not translated');
        $this->assertSame('pin', $byName['map-and-table']->icon, 'an explicit icon is not kept');
        $this->assertSame(Presentation::categoryIcon('calendar'), $byName['calendar']->icon, 'a template without an icon does not take its category\'s');
    }

    public function testPartialsAreNotPresentations(): void
    {
        $names = array_map(static fn (Presentation $p) => $p->name, $this->catalog()->all());

        $this->assertNotContains('_card', $names);
        $this->assertNotContains('_item-fields', $names);
    }

    public function testACustomTemplateIsListedWithWhatItsHeaderDeclares(): void
    {
        $this->makeDirectory(self::CUSTOM_DIR);
        file_put_contents(self::WITH_HEADER, "{# presentation\n   label: Galerie photo\n   category: card\n   icon: photo\n   requires: image, description\n#}\n<ul>{% for item in items %}<li>{{ item.title }}</li>{% endfor %}</ul>\n");
        file_put_contents(self::BARE, "<ul>{% for item in items %}<li>{{ item.title }}</li>{% endfor %}</ul>\n");

        $catalog = $this->catalog();

        $gallery = $catalog->get('zz-probe-gallery');
        $this->assertNotNull($gallery, 'a template dropped in custom/ is not listed');
        $this->assertSame('Galerie photo', $gallery->label, 'a literal label is not kept as written');
        $this->assertSame('card', $gallery->category);
        $this->assertSame('photo', $gallery->icon);
        $this->assertSame([FieldRole::IMAGE, FieldRole::DESCRIPTION], $gallery->requires);
        $this->assertTrue($gallery->custom);
        $this->assertFalse($gallery->shared);
        $this->assertTrue($this->catalog()->isCustomServer('zz-probe-gallery'), 'a wiki\'s template is drawn on the server');

        $bare = $catalog->get('zz-probe-bare.twig');
        $this->assertNotNull($bare, 'a template with no header is not listed');
        $this->assertSame('zz-probe-bare', $bare->label, 'a template with no header is not named after its file');
        $this->assertSame('other', $bare->category, 'a wiki\'s template without a valid header goes with the others');
        $this->assertSame([], $bare->requires);
    }

    /** Ticket 18: a list template an admin saved from the screens lives in the database, and is offered like a file. */
    public function testAPresentationSavedInTheDatabaseIsListed(): void
    {
        $this->getWiki()->services->get(\YesWiki\Render\Service\TemplateOverrides::class)->save(
            'core/presentations/zz-probe-saved.twig',
            "{# presentation\n   label: Enregistrée\n   category: list\n#}\n<ul></ul>\n"
        );

        $byName = array_column(array_map(fn ($p) => ['name' => $p->name, 'p' => $p], $this->catalog()->all()), 'p', 'name');
        $this->assertArrayHasKey('zz-probe-saved', $byName);
        $this->assertSame('Enregistrée', $byName['zz-probe-saved']->label);
    }

    public function testAFormIsOfferedOnlyWhatItsFieldsCanDraw(): void
    {
        $catalog = $this->catalog();

        $shipped = static fn (array $presentations) => array_values(array_map(
            static fn (Presentation $p) => $p->name,
            array_filter($presentations, static fn (Presentation $p) => !$p->custom)
        ));
        $plain = $shipped($catalog->fitting($this->plainForm()));
        $this->assertSame(['card', 'list', 'print-affiche', 'print-badges', 'print-cartels', 'print-cartes', 'print-chevalet', 'print-croix', 'print-cube', 'print-pied', 'print-totem', 'print-tour', 'print-triangle', 'print-zine', 'table'], $plain, 'a form with only a text field is offered a date or a map display');

        $rich = $shipped($catalog->fitting($this->richForm()));
        foreach (['card', 'list', 'table', 'timeline', 'print-frise', 'calendar', 'map', 'map-and-table'] as $name) {
            $this->assertContains($name, $rich, "{$name} is not offered to a form with a date and a location");
        }
    }

    public function testTheSwitcherGroupsByCategoryInAFixedOrderAndSkipsEmptyOnes(): void
    {
        $catalog = $this->catalog();

        $plain = $catalog->switcherFor($this->plainForm());
        $this->assertSame(['card', 'list', 'table'], array_column($plain, 'name'));

        $rich = $catalog->switcherFor($this->richForm());
        $this->assertSame(['card', 'list', 'table', 'map', 'calendar'], array_column($rich, 'name'));
        $byCategory = array_column($rich, 'presentations', 'name');
        $this->assertSame(['list'], array_column($byCategory['list'], 'name'));
        $this->assertSame(['calendar', 'timeline'], array_column($byCategory['calendar'], 'name'));
        $this->assertSame(['map', 'map-and-table'], array_column($byCategory['map'], 'name'));
        $this->assertArrayNotHasKey('print', $byCategory, 'a visitor cannot switch a list to a printable');
        $this->assertSame(_t('PRESENTATION_FAMILY_MAP'), $rich[3]['label']);
        $this->assertSame('map-2', $rich[3]['icon']);
    }

    public function testRequiredRolesCoverTheCatalogAndTheTemplatesOutsideIt(): void
    {
        $catalog = $this->catalog();

        $this->assertSame([FieldRole::GEOLOCATION], $catalog->requiredRoles('map.twig'));
        $this->assertSame([FieldRole::START_DATE], $catalog->requiredRoles('calendar'));
        $this->assertSame([], $catalog->requiredRoles('card'));
        $this->assertSame([FieldRole::START_DATE], $catalog->requiredRoles('agenda'), 'the legacy agenda lost its requirement');
        $this->assertSame([], $catalog->requiredRoles('no-such-template'));
    }

    /** @return array<string, mixed> */
    private function plainForm(): array
    {
        if (self::$plainFormId === null) {
            self::$plainFormId = $this->createForm('PresentationCatalogTest plain', [
                ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre'],
            ]);
        }

        return $this->form(self::$plainFormId);
    }

    /** @return array<string, mixed> */
    private function richForm(): array
    {
        if (self::$richFormId === null) {
            self::$richFormId = $this->createForm('PresentationCatalogTest rich', [
                ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre'],
                ['type' => 'listedatedeb', 'name' => 'bf_date_debut_evenement', 'label' => 'Début'],
                ['type' => 'map', 'name' => 'bf_latitude', 'label' => 'bf_longitude'],
            ]);
        }

        return $this->form(self::$richFormId);
    }

    /** @param list<array<string, string>> $fields */
    private function createForm(string $label, array $fields): string
    {
        $formManager = $this->getWiki()->services->get(FormManager::class);
        $id = 9700;
        while ($formManager->getOne((string)$id) !== null) {
            $id++;
        }
        $this->assertSame(0, $formManager->create([
            'id' => (string)$id,
            'label' => $label,
            'entry_title_template' => '{{bf_titre}}',
            'template' => $fields,
        ]));

        return (string)$id;
    }

    /** @return array<string, mixed> */
    private function form(string $id): array
    {
        $form = $this->getWiki()->services->get(FormManager::class)->getOne($id);
        $this->assertNotNull($form);

        return $form;
    }
}
