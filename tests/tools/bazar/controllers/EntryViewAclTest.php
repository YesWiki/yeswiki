<?php

namespace YesWiki\Test\Bazar\Controller;

use YesWiki\Bazar\Controller\EntryController;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\AclService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * An entry viewed by its tag is rendered only to a reader allowed to read it.
 */
class EntryViewAclTest extends YesWikiTestCase
{
    private const SECRET = 'ENTRY-VIEW-ACL-SECRET';

    private $wiki;
    private $entryManager;
    private $formManager;
    private $aclService;
    private string $formId;
    private array $tags = [];

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->entryManager = $this->wiki->services->get(EntryManager::class);
        $this->formManager = $this->wiki->services->get(FormManager::class);
        $this->aclService = $this->wiki->services->get(AclService::class);
        $this->wiki->services->get(AuthController::class)->logout();
        $this->formId = $this->formManager->create([
            'bn_label_nature' => 'Entry view acl test form',
            'bn_template' => "texte***bf_titre***Titre***60***255*** *** *** ***1***\n"
                . "textelong***bf_description***Description***5***5*** *** *** ***0***\n",
            'bn_condition' => '',
        ]);
    }

    protected function tearDown(): void
    {
        $this->wiki->services->get(AuthController::class)->logout();
        foreach ($this->tags as $tag) {
            $this->entryManager->delete($tag, true);
            $this->aclService->delete($tag);
        }
        $this->formManager->delete($this->formId);
    }

    public function testARestrictedEntryIsNotRenderedToAnAnonymousReader()
    {
        $tag = $this->createEntry('Entry view acl restricted', '@admins');

        $html = $this->wiki->services->get(EntryController::class)->view($tag);

        $this->assertStringNotContainsString(self::SECRET, $html);
        $this->assertStringContainsString(_t('ERROR_NO_ACCESS'), $html);
    }

    public function testAPublicEntryIsRenderedToAnAnonymousReader()
    {
        $tag = $this->createEntry('Entry view acl public', '*');

        $html = $this->wiki->services->get(EntryController::class)->view($tag);

        $this->assertStringContainsString(self::SECRET, $html);
    }

    private function createEntry(string $title, string $readAcl): string
    {
        $entry = $this->entryManager->create($this->formId, [
            'antispam' => 1,
            'bf_titre' => $title . ' ' . self::SECRET,
            'bf_description' => self::SECRET,
        ]);
        $this->tags[] = $entry['id_fiche'];
        $this->aclService->save($entry['id_fiche'], 'read', $readAcl);

        return $entry['id_fiche'];
    }
}
