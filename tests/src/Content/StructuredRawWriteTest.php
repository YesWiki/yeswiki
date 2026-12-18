<?php

namespace YesWiki\Test\Content;

use Symfony\Component\HttpFoundation\Request;
use YesWiki\Content\Api\PageApiController;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\ListManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\StringUtilService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * Writing an entry, a form or a list as a raw page, restoring one of its revisions or translating it goes through its own rules.
 */
class StructuredRawWriteTest extends YesWikiTestCase
{
    private const WRITER = 'StructuredRawWriteWriter';

    private int $formId;
    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $services = self::getWiki()->services;
        $users = $services->get(UserManager::class);
        $services->get(AuthenticationService::class)->logout();
        if (!$users->getOneByName(self::WRITER)) {
            $users->create(self::WRITER, 'structuredrawwrite@example.com', 'Aa1!aaaaStructured');
        }
        $forms = $services->get(FormManager::class);
        $this->formId = $forms->findNewId();
        $forms->create([
            'id' => $this->formId,
            'label' => 'StructuredRawWriteTest',
            'template' => json_encode([
                ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre'],
                ['type' => 'texte', 'name' => 'bf_statut', 'label' => 'Statut', 'write_access' => '@admins'],
                ['type' => 'texte', 'name' => 'bf_note', 'label' => 'Note', 'read_access' => '@admins', 'write_access' => '@admins'],
            ]),
            'condition' => '',
        ]);
        $this->tag = $services->get(EntryManager::class)->create($this->formId, ['antispam' => 1, 'bf_titre' => 'A project'])['tag'];
        $acls = $services->get(AclService::class);
        $acls->saveMany($this->tag, ['read' => '*', 'write' => '*']);
        $pages = $services->get(PageManager::class);
        $pages->save($this->tag, ['bf_statut' => 'refused', 'bf_note' => 'internal'] + $this->stored($this->tag), '', true);
        self::actAs(self::WRITER);
    }

    protected function tearDown(): void
    {
        $services = self::getWiki()->services;
        $services->get(AuthenticationService::class)->logout();
        $services->get(EntryManager::class)->delete($this->tag, true);
        $services->get(FormManager::class)->delete($this->formId);
        $users = $services->get(UserManager::class);
        if ($user = $users->getOneByName(self::WRITER)) {
            $users->delete($user);
        }
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function stored(string $tag): array
    {
        $page = self::getWiki()->services->get(PageManager::class)->getOne($tag, null, false, true);

        return is_array($page['body'] ?? null) ? $page['body'] : [];
    }

    private function rawSave(string $tag, string $body): int
    {
        $controller = self::getWiki()->services->get(PageApiController::class);

        return $controller->savePage(Request::create('/api/pages/' . $tag, 'POST', ['body' => $body]), $tag)->getStatusCode();
    }

    public function testRestoringARevisionKeepsTheFieldsTheWriterMayNotEdit(): void
    {
        $revision = ['bf_titre' => 'An older title', 'bf_statut' => 'validated', 'bf_note' => ''] + $this->stored($this->tag);

        self::getWiki()->services->get(EntryManager::class)->restoreRevision($this->tag, $revision);

        $stored = $this->stored($this->tag);
        $this->assertSame('An older title', $stored['bf_titre']);
        $this->assertSame('refused', $stored['bf_statut']);
        $this->assertSame('internal', $stored['bf_note']);
    }

    public function testTheRawPageApiRefusesAnEntry(): void
    {
        $this->assertSame(403, $this->rawSave($this->tag, 'wiped'));
        $this->assertSame('refused', $this->stored($this->tag)['bf_statut']);
    }

    public function testTheRawPageApiRefusesAFormEvenWhenItsPageIsOpenToWriting(): void
    {
        $services = self::getWiki()->services;
        $formTag = (string)($services->get(FormManager::class)->getOne($this->formId)['tag'] ?? '');
        $services->get(AclService::class)->save($formTag, 'write', '*');
        $before = $this->stored($formTag);

        $this->assertSame(403, $this->rawSave($formTag, 'hijacked'));
        $this->assertSame($before, $this->stored($formTag));
    }

    public function testTheRawPageApiRefusesAList(): void
    {
        $services = self::getWiki()->services;
        self::actAs(null);
        $listTag = (string)$services->get(ListManager::class)->create('Raw write list', [['id' => 'a', 'label' => 'A', 'children' => []]]);
        $services->get(AclService::class)->save($listTag, 'write', '*');
        self::actAs(self::WRITER);

        try {
            $before = $this->stored($listTag);
            $this->assertSame(403, $this->rawSave($listTag, '<img src=x onerror=alert(1)>'));
            $this->assertSame($before, $this->stored($listTag));
        } finally {
            $services->get(PageManager::class)->deleteOrphaned($listTag);
        }
    }

    public function testAnOrdinaryPageIsStillWrittenThroughTheRawPageApi(): void
    {
        $services = self::getWiki()->services;
        $tag = 'RawWriteOrdinaryPage' . StringUtilService::generateRandomString(8, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');

        try {
            $this->assertSame(200, $this->rawSave($tag, 'plain text'));
            $this->assertSame('plain text', PageBody::content($this->stored($tag)));
        } finally {
            $services->get(PageManager::class)->deleteOrphaned($tag);
        }
    }

    public function testATranslationOfAFieldTheWriterMayNotEditIsDropped(): void
    {
        $services = self::getWiki()->services;

        $services->get(EntryManager::class)->saveTranslations($this->tag, 'en', ['bf_titre' => 'A translated title', 'bf_statut' => 'validated']);

        $translations = $this->stored($this->tag)['__translation']['en'] ?? [];
        $this->assertSame('A translated title', $translations['bf_titre'] ?? null);
        $this->assertArrayNotHasKey('bf_statut', $translations);
    }
}
