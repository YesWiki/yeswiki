<?php

namespace YesWiki\Test\Bazar\Field;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Bazar\Service\SearchManager;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\DbService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * A field that links to entries offers the titles its reader may see, and reads them once.
 */
class EntryFieldOptionsTest extends YesWikiTestCase
{
    private $wiki;
    private $services;
    private array $config;
    private array $forms = [];
    private array $tags = [];
    private array $offered = [];

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->config = $this->wiki->config;
        $this->wiki->config['other_languages'] = [];
        $this->services = $this->wiki->services;
        $this->services->get(AuthController::class)->logout();
    }

    protected function tearDown(): void
    {
        $this->wiki->config = $this->config;
        foreach ($this->tags as $tag) {
            $this->services->get(EntryManager::class)->delete($tag, true);
            $this->services->get(AclService::class)->delete($tag);
        }
        array_map(fn ($id) => $this->services->get(FormManager::class)->delete($id), $this->forms);
    }

    public static function types(): array
    {
        return [
            'select' => ['listefiche', []],
            'checkbox' => ['checkboxfiche', []],
            'radio' => ['radiofiche', []],
            'select, translated wiki' => ['listefiche', ['es', 'pt']],
        ];
    }

    #[DataProvider('types')]
    public function testItOffersTheReadableEntriesSortedByTitle(string $type, array $languages)
    {
        $this->wiki->config['other_languages'] = $languages;
        $field = $this->field($type, '*');

        $this->assertSame($this->offered, $field->getOptions());
        $this->assertSame($this->offered, $field->jsonSerialize()['options']);
    }

    #[DataProvider('types')]
    public function testARestrictedTitleIsNotOffered(string $type, array $languages)
    {
        $this->wiki->config['other_languages'] = $languages;
        $options = @$this->field($type, '@admins')->getOptions();

        $this->assertStringNotContainsString('Entry option', json_encode($options));
    }

    public function testFieldsOnTheSameFormReadItOnce()
    {
        $first = $this->field('listefiche', '*');
        $second = $this->fieldOn('radiofiche', $this->forms[0]);
        $first->getOptions();
        $searches = $this->cachedSearches();
        $second->getOptions();

        $this->assertCount(1, $searches);
        $this->assertSame($searches, $this->cachedSearches());
    }

    public function testAnEntryWithAnEmptyBodyIsNotFound()
    {
        $this->field('listefiche', '*');
        $tag = $this->tags[0];
        $db = $this->services->get(DbService::class);
        $db->query("UPDATE {$db->prefixTable('pages')} SET body = 'null' WHERE tag = '{$db->escape($tag)}'");
        $found = $this->services->get(SearchManager::class)->search(['tags' => [$tag]], true, true);

        $this->assertSame([], $found);
    }

    private function cachedSearches(): array
    {
        $db = $this->services->get(DbService::class);
        $cache = (new \ReflectionProperty(DbService::class, 'readCache'))->getValue($db);

        return array_values(array_filter(array_keys($cache), fn ($query) => str_contains($query, 'filteredPages')));
    }

    private function field(string $type, string $titleReadAcl)
    {
        $linked = $this->form("texte***bf_titre***Titre***60***255*** *** ***text***1*** *** *** {$titleReadAcl} *** * *** *** *** ***\n");
        foreach (['Entry option B' => '*', 'Entry option A' => '*', 'Entry option secret' => '@admins'] as $title => $acl) {
            $tag = $this->services->get(EntryManager::class)->create($linked, ['antispam' => 1, 'bf_titre' => $title])['id_fiche'];
            $this->services->get(AclService::class)->save($tag, 'read', $acl);
            $this->tags[] = $tag;
        }
        $this->offered = [$this->tags[1] => 'Entry option A', $this->tags[0] => 'Entry option B'];

        return $this->fieldOn($type, $linked);
    }

    private function fieldOn(string $type, string $linked)
    {
        $form = $this->form("texte***bf_titre***Titre***60***255*** *** ***text***1*** *** *** * *** * *** *** *** ***\n"
            . "{$type}***{$linked}***Lien*** *** *** ***bf_link*** ***0*** *** *** * *** * *** *** *** ***\n");

        return $this->services->get(FormManager::class)->getOne($form)['prepared'][1];
    }

    private function form(string $template): string
    {
        return $this->forms[] = (string)$this->services->get(FormManager::class)->create(['bn_label_nature' => 'Entry field options', 'bn_template' => $template, 'bn_condition' => '', 'bn_description' => '']);
    }
}
