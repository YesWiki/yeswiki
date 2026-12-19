<?php

namespace YesWiki\Test\Content;

use YesWiki\Content\Controller\EntryController;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The identifier of the event an entry repeats is shown as text, whatever was sent with the entry. */
class RecurrenceParentLinkTest extends YesWikiTestCase
{
    private string $formId;
    private string $tag = '';

    protected function setUp(): void
    {
        parent::setUp();
        $forms = $this->getWiki()->services->get(FormManager::class);
        $this->formId = (string)$forms->findNewId();
        $forms->create([
            'id' => $this->formId,
            'label' => 'Recurrence parent link test',
            'template' => implode("\n", [
                'texte***bf_titre***Titre***60***255*** *** ***text***1*** *** *** * *** * *** *** *** ***',
                'jour***bf_date_debut_evenement***Debut*** *** *** *** *** ***1*** *** *** * *** * *** *** *** ***',
                'jour***bf_date_fin_evenement***Fin*** *** *** *** *** ***1*** *** *** * *** * *** *** *** ***',
            ]),
        ]);
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        if ($this->tag !== '') {
            $services->get(EntryManager::class)->delete($this->tag, true);
        }
        $services->get(FormManager::class)->delete($this->formId);
        parent::tearDown();
    }

    public function testTheParentIsShownAsText(): void
    {
        $services = $this->getWiki()->services;
        $entry = $services->get(EntryManager::class)->create($this->formId, [
            'antispam' => 1,
            'bf_titre' => 'Recurrence parent link',
            'bf_date_debut_evenement' => '2026-12-19',
            'bf_date_fin_evenement' => '2026-12-20',
            'bf_date_fin_evenement_data' => '{"recurrentParentId":"<img src=x onerror=alert(1)>"}',
        ]);
        $this->tag = (string)$entry['tag'];

        $view = $services->get(EntryController::class)->view($this->tag);
        $input = $services->get(FormManager::class)->findFieldFromNameOrPropertyName('bf_date_fin_evenement', $this->formId)
            ?->renderInputIfPermitted($services->get(EntryManager::class)->getOne($this->tag, false, null, true, true));

        foreach ([$view, (string)$input] as $html) {
            $this->assertStringContainsString('&lt;img src=x', $html);
            $this->assertStringNotContainsString('<img src=x', $html);
        }
    }
}
