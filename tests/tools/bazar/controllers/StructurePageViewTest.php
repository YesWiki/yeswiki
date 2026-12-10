<?php

namespace YesWiki\Test\Bazar\Controller;

use Symfony\Component\HttpFoundation\Request;
use YesWiki\Bazar\Controller\FormController;
use YesWiki\Bazar\Controller\ListController;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Bazar\Service\ListManager;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Controller\UserController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * A form page and a list page show what they hold instead of their JSON, and are edited at their own tag.
 */
class StructurePageViewTest extends YesWikiTestCase
{
    private const TEMPLATE = "texte***bf_titre***Structure page title field***60***255*** *** ***text***1*** *** *** * *** * *** *** *** ***\n"
        . "texte***bf_ville***Structure page town field***60***255*** *** ***text***0*** *** *** * *** * *** *** *** ***\n";

    private $wiki;
    private $formId;
    private $formTag;
    private $entryTag;
    private $listId;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->wiki->request = Request::create($this->wiki->config['base_url']);
        $forms = $this->wiki->services->get(FormManager::class);
        $this->formId = $forms->create(['bn_label_nature' => 'Structure page form', 'bn_template' => self::TEMPLATE, 'bn_condition' => '', 'bn_description' => 'Structure page <b>description</b>']);
        $this->formTag = $forms->getPageTagFromId($this->formId);
        $this->entryTag = $this->wiki->services->get(EntryManager::class)->create($this->formId, ['antispam' => 1, 'bf_titre' => 'Structure page entry', 'bf_ville' => 'Structure page town'])['id_fiche'];
        $this->wiki->services->get(AclService::class)->save($this->entryTag, 'read', '*');
        $this->listId = $this->wiki->services->get(ListManager::class)->create('Structure page list', [
            ['id' => 'fruit', 'label' => 'Structure page fruit', 'children' => [['id' => 'apple', 'label' => 'Structure page apple']]],
            ['id' => 'veg', 'label' => 'Structure page vegetable'],
        ], 'StructurePageViewList');
        $this->wiki->services->get(AclService::class)->save($this->listId, 'write', '@admins');
    }

    protected function tearDown(): void
    {
        $this->loginAsAdmin();
        $this->wiki->services->get(EntryManager::class)->delete($this->entryTag, true);
        $this->wiki->services->get(AclService::class)->delete($this->entryTag);
        $this->wiki->services->get(FormManager::class)->delete($this->formId);
        $this->wiki->services->get(ListManager::class)->delete($this->listId);
        $this->wiki->services->get(AclService::class)->delete($this->listId);
        $this->wiki->services->get(AuthController::class)->logout();
        $this->wiki->request = Request::create($this->wiki->config['base_url']);
    }

    public function testAFormPageListsItsEntriesInAnAccordion()
    {
        $this->loginAsAdmin();
        $html = $this->wiki->services->get(FormController::class)->view($this->page($this->formTag));

        $this->assertStringContainsString('Structure page form', $html);
        $this->assertStringContainsString('Structure page &lt;b&gt;description&lt;/b&gt;', $html);
        $this->assertStringContainsString('accordion-group', $html);
        $this->assertStringContainsString('Structure page entry', $html);
        $this->assertStringNotContainsString('"template"', $html);
        $this->assertStringContainsString(htmlspecialchars($this->wiki->href('edit', $this->formTag), ENT_QUOTES), $html);
        $this->assertStringContainsString(htmlspecialchars($this->wiki->href('', $this->formTag, ['vue' => 'saisir'], false), ENT_QUOTES), $html);
    }

    public function testOnlyAFormEditorIsOfferedTheEditButton()
    {
        $html = $this->wiki->services->get(FormController::class)->view($this->page($this->formTag));

        $this->assertStringContainsString('Structure page entry', $html);
        $this->assertStringNotContainsString(htmlspecialchars($this->wiki->href('edit', $this->formTag), ENT_QUOTES), $html);
    }

    public function testAFormPageOpensItsEntryFormAtItsOwnTag()
    {
        $this->wiki->request = Request::create($this->wiki->config['base_url'], 'GET', ['vue' => 'saisir']);
        $html = $this->wiki->services->get(FormController::class)->view($this->page($this->formTag));

        $this->assertStringContainsString('name="bf_titre"', $html);
        $this->assertStringContainsString('Structure page town field', $html);
        $this->assertStringNotContainsString('accordion-group', $html);
    }

    public function testAFormIsEditedAtItsOwnTag()
    {
        $this->loginAsAdmin();
        $html = $this->wiki->services->get(FormController::class)->editor($this->formTag);

        $this->assertStringContainsString('Structure page form', $html);
        $this->assertStringContainsString('form-builder', $html);
        $this->assertNull($this->wiki->services->get(FormController::class)->editor($this->listId));
    }

    public function testAListPageShowsItsValuesAndNotItsJson()
    {
        $this->loginAsAdmin();
        $html = $this->wiki->services->get(ListController::class)->view($this->page($this->listId));

        foreach (['Structure page fruit', 'Structure page apple', 'Structure page vegetable', 'apple', 'veg'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('"nodes"', $html);
        $this->assertStringContainsString(htmlspecialchars($this->wiki->href('edit', $this->listId), ENT_QUOTES), $html);
    }

    public function testAListIsEditedAtItsOwnTagByWhoeverMayWriteIt()
    {
        $this->assertNull($this->wiki->services->get(ListController::class)->editor($this->listId));

        $this->loginAsAdmin();
        $html = $this->wiki->services->get(ListController::class)->editor($this->listId);

        $this->assertStringContainsString('list-form', $html);
        $this->assertStringContainsString('Structure page list', $html);
        $this->assertNull($this->wiki->services->get(ListController::class)->editor($this->formTag));
    }

    private function page(string $tag): array
    {
        return $this->wiki->services->get(PageManager::class)->getOne($tag, null, false, true);
    }

    private function loginAsAdmin(): void
    {
        $admin = $this->wiki->services->get(UserController::class)->getFirstAdmin();
        $this->wiki->services->get(AuthController::class)->login($this->wiki->services->get(UserManager::class)->getOneByName($admin));
    }
}
