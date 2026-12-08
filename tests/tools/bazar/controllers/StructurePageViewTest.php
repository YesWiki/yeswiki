<?php

namespace YesWiki\Test\Bazar\Controller;

use YesWiki\Bazar\Controller\FormController;
use YesWiki\Bazar\Controller\ListController;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Bazar\Service\ListManager;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Controller\UserController;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * A form page and a list page show what they define instead of their JSON, and their edit link opens the matching editor.
 */
class StructurePageViewTest extends YesWikiTestCase
{
    private const TEMPLATE = "texte***bf_titre***Structure page title field***60***255*** *** ***text***1*** *** *** * *** * *** *** *** ***\n"
        . "texte***bf_ville***Structure page town field***60***255*** *** ***text***0*** *** *** * *** * *** *** *** ***\n";

    private $wiki;
    private $formId;
    private $listId;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->formId = $this->wiki->services->get(FormManager::class)->create(['bn_label_nature' => 'Structure page form', 'bn_template' => self::TEMPLATE, 'bn_condition' => '', 'bn_description' => 'Structure page <b>description</b>']);
        $this->listId = $this->wiki->services->get(ListManager::class)->create('Structure page list', [
            ['id' => 'fruit', 'label' => 'Structure page fruit', 'children' => [['id' => 'apple', 'label' => 'Structure page apple']]],
            ['id' => 'veg', 'label' => 'Structure page vegetable'],
        ], 'StructurePageViewList');
    }

    protected function tearDown(): void
    {
        $this->loginAsAdmin();
        $this->wiki->services->get(FormManager::class)->delete($this->formId);
        $this->wiki->services->get(ListManager::class)->delete($this->listId);
        $this->wiki->services->get(AuthController::class)->logout();
    }

    public function testAFormPageShowsItsFieldsAndNotItsJson()
    {
        $this->loginAsAdmin();
        $tag = $this->wiki->services->get(FormManager::class)->getPageTagFromId($this->formId);
        $html = $this->wiki->services->get(FormController::class)->view($this->page($tag));

        $this->assertStringContainsString('Structure page title field', $html);
        $this->assertStringContainsString('Structure page town field', $html);
        $this->assertStringContainsString('Structure page &lt;b&gt;description&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('"template"', $html);
        $this->assertStringContainsString(htmlspecialchars($this->wiki->href('edit', $tag), ENT_QUOTES), $html);
    }

    public function testOnlyAFormEditorIsOfferedTheEditButton()
    {
        $tag = $this->wiki->services->get(FormManager::class)->getPageTagFromId($this->formId);
        $html = $this->wiki->services->get(FormController::class)->view($this->page($tag));

        $this->assertStringContainsString('Structure page title field', $html);
        $this->assertStringNotContainsString(htmlspecialchars($this->wiki->href('edit', $tag), ENT_QUOTES), $html);
    }

    public function testAFormPageIsEditedInTheFormEditor()
    {
        $tag = $this->wiki->services->get(FormManager::class)->getPageTagFromId($this->formId);
        $url = $this->wiki->services->get(FormController::class)->editUrl($tag);

        $this->assertSame($this->wiki->href('', 'BazaR', ['vue' => 'formulaire', 'action' => 'modif', 'idformulaire' => $this->formId], false), $url);
        $this->assertNull($this->wiki->services->get(FormController::class)->editUrl($this->listId));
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

    public function testAListPageIsEditedInTheListEditor()
    {
        $url = $this->wiki->services->get(ListController::class)->editUrl($this->listId);

        $this->assertSame($this->wiki->href('', 'BazaR', ['vue' => 'listes', 'action' => 'modif_liste', 'idliste' => $this->listId], false), $url);
        $tag = $this->wiki->services->get(FormManager::class)->getPageTagFromId($this->formId);
        $this->assertNull($this->wiki->services->get(ListController::class)->editUrl($tag));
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
