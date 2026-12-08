<?php

namespace YesWiki\Test\Content;

use YesWiki\Content\Controller\EntryController;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** An entry viewed by its tag is rendered only to a reader allowed to read it. */
class EntryViewAclTest extends YesWikiTestCase
{
    private const SECRET = 'ENTRY-VIEW-ACL-SECRET';

    private string $formId;
    /** @var list<string> */
    private array $tags = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::actAs(null);
        $formManager = $this->getWiki()->services->get(FormManager::class);
        $this->formId = (string)$formManager->findNewId();
        $formManager->create([
            'id' => $this->formId,
            'label' => 'EntryViewAclTest form',
            'template' => json_encode([
                ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre', 'required' => '1'],
                ['type' => 'textelong', 'name' => 'bf_description', 'label' => 'Description'],
            ]),
            'condition' => '',
        ]);
    }

    protected function tearDown(): void
    {
        self::actAs(null);
        $services = $this->getWiki()->services;
        foreach ($this->tags as $tag) {
            if ($services->get(EntryManager::class)->isEntry($tag)) {
                $services->get(EntryManager::class)->delete($tag, true);
            }
            $services->get(AclService::class)->delete($tag);
        }
        $services->get(FormManager::class)->delete($this->formId);
        parent::tearDown();
    }

    public function testARestrictedEntryIsNotRenderedToAnAnonymousReader(): void
    {
        $tag = $this->createEntry('EntryViewAclTestRestricted', '@admins');

        $html = (string)$this->getWiki()->services->get(EntryController::class)->view($tag);

        $this->assertStringNotContainsString(self::SECRET, $html);
        $this->assertStringContainsString(_t('ERROR_NO_ACCESS'), $html);
    }

    public function testAPublicEntryIsRenderedToAnAnonymousReader(): void
    {
        $tag = $this->createEntry('EntryViewAclTestPublic', '*');

        $html = (string)$this->getWiki()->services->get(EntryController::class)->view($tag);

        $this->assertStringContainsString(self::SECRET, $html);
    }

    private function createEntry(string $tag, string $readAcl): string
    {
        $services = $this->getWiki()->services;
        $services->get(EntryManager::class)->create($this->formId, [
            'antispam' => 1,
            'tag' => $tag,
            'bf_titre' => $tag . ' ' . self::SECRET,
            'bf_description' => self::SECRET,
        ]);
        $this->tags[] = $tag;
        $services->get(AclService::class)->save($tag, 'read', $readAcl);

        return $tag;
    }
}
