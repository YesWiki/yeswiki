<?php

namespace YesWiki\Test\Bazar\Field;

use YesWiki\Bazar\Controller\EntryController;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Core\Service\TemplateEngine;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * The identifier of the event an entry repeats is shown as text, whatever was sent with the entry.
 */
class RecurrenceParentLinkTest extends YesWikiTestCase
{
    private $wiki;
    private $formId;
    private ?string $tag = null;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $formManager = $this->wiki->services->get(FormManager::class);
        $this->formId = $formManager->create([
            'bn_id_nature' => $formManager->findNewId() + 5000,
            'bn_label_nature' => 'Recurrence parent link test form',
            'bn_template' => implode("\n", [
                'texte***bf_titre***Titre***60***255*** *** ***text***1*** *** *** * *** * *** *** *** ***',
                'jour***bf_date_debut_evenement***Debut*** *** *** *** *** ***1*** *** *** * *** * *** *** *** ***',
                'jour***bf_date_fin_evenement***Fin*** *** *** *** *** ***1*** *** *** * *** * *** *** *** ***',
            ]),
            'bn_condition' => '',
        ]);
    }

    protected function tearDown(): void
    {
        $services = $this->wiki->services;
        if ($this->tag !== null) {
            $services->get(EntryManager::class)->delete($this->tag, true);
        }
        $services->get(FormManager::class)->delete($this->formId);
    }

    public function testTheParentIsShownAsText()
    {
        $services = $this->wiki->services;
        $entry = $services->get(EntryManager::class)->create($this->formId, [
            'antispam' => 1,
            'bf_titre' => 'Recurrence parent link',
            'bf_date_debut_evenement' => '2026-12-19',
            'bf_date_fin_evenement' => '2026-12-20',
            'bf_date_fin_evenement_data' => '{"recurrentParentId":"<img src=x onerror=alert(1)>"}',
        ]);
        $this->tag = $entry['id_fiche'];

        $html = $services->get(EntryController::class)->view($this->tag);

        $this->assertStringContainsString('&lt;img src=x', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
    }

    public function testATranslationIsDecodedButNotItsParameters()
    {
        $GLOBALS['translations']['RECURRENCE_PARENT_LINK_TEST'] = 'd&eacute;j&agrave; %{name}';

        $this->assertSame('déjà &lt;b&gt;', TemplateEngine::translateDecoded('RECURRENCE_PARENT_LINK_TEST', ['name' => '&lt;b&gt;']));
        unset($GLOBALS['translations']['RECURRENCE_PARENT_LINK_TEST']);
    }
}
