<?php

namespace YesWiki\Test\Bazar\Service;

use Symfony\Component\HttpFoundation\Request;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Bazar\Service\ListManager;
use YesWiki\Core\Controller\ApiController;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * Writing an entry, a form or a list as a raw page goes through its own service, never around it.
 */
class BazarRawPageWriteTest extends YesWikiTestCase
{
    private const WRITER = 'EntryRawWriteFieldAclWriter';
    private const TEMPLATE = "texte***bf_titre***Titre***60***255*** *** ***text***1*** *** *** * *** * *** *** *** ***\n"
        . "texte***bf_statut***Statut***60***255*** *** ***text***0*** *** *** * ***@admins*** *** *** ***\n"
        . 'texte***bf_note***Note***60***255*** *** ***text***0*** *** ***@admins***@admins*** *** *** ***';

    private $wiki;
    private string $formId;
    private string $tag;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $users = $this->wiki->services->get(UserManager::class);
        $this->wiki->services->get(AuthController::class)->logout();
        if (!$users->getOneByName(self::WRITER)) {
            $users->create(['name' => self::WRITER, 'email' => 'entryrawwritefieldacl@example.com', 'password' => 'a-long-enough-password']);
        }
        $this->formId = $this->wiki->services->get(FormManager::class)->create(['bn_label_nature' => 'Raw write field acl', 'bn_template' => self::TEMPLATE, 'bn_condition' => '', 'bn_description' => '']);
        $this->tag = $this->wiki->services->get(EntryManager::class)->create($this->formId, ['antispam' => 1, 'bf_titre' => 'A project'])['id_fiche'];
        $acls = $this->wiki->services->get(AclService::class);
        $acls->save($this->tag, 'read', '*');
        $acls->save($this->tag, 'write', '*');
        $pages = $this->wiki->services->get(PageManager::class);
        $body = json_decode($pages->getOne($this->tag, null, false, true)['body'], true);
        $pages->save($this->tag, json_encode(['bf_statut' => 'refused', 'bf_note' => 'internal'] + $body), '', true);
        $this->wiki->services->get(AuthController::class)->login($users->getOneByName(self::WRITER));
    }

    protected function tearDown(): void
    {
        $this->wiki->services->get(AuthController::class)->logout();
        $this->wiki->services->get(EntryManager::class)->delete($this->tag, true);
        $this->wiki->services->get(AclService::class)->delete($this->tag);
        $this->wiki->services->get(FormManager::class)->delete($this->formId);
        $users = $this->wiki->services->get(UserManager::class);
        if ($user = $users->getOneByName(self::WRITER)) {
            $users->delete($user);
        }
    }

    private function stored(): array
    {
        return json_decode($this->wiki->services->get(PageManager::class)->getOne($this->tag, null, false, true)['body'], true);
    }

    public function testRestoringARevisionKeepsTheFieldsTheWriterMayNotEdit()
    {
        $revision = ['bf_titre' => 'An older title', 'bf_statut' => 'validated', 'bf_note' => ''] + $this->stored();

        $this->wiki->services->get(EntryManager::class)->restoreRevision($this->tag, $revision);

        $stored = $this->stored();
        $this->assertSame('An older title', $stored['bf_titre']);
        $this->assertSame('refused', $stored['bf_statut']);
        $this->assertSame('internal', $stored['bf_note']);
    }

    public function testTheRawPageApiRefusesAnEntryToSomeoneWhoIsNotAdmin()
    {
        $controller = new ApiController();
        $controller->setWiki($this->wiki);
        $body = json_encode(['bf_statut' => 'validated', 'bf_note' => 'overwritten'] + $this->stored());

        $response = $controller->savePage(new Request([], ['body' => $body]), $this->tag);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('refused', $this->stored()['bf_statut']);
        $this->assertSame('internal', $this->stored()['bf_note']);
    }

    private function rawSaveAsWriter(string $tag, string $body): int
    {
        $controller = new ApiController();
        $controller->setWiki($this->wiki);

        return $controller->savePage(new Request([], ['body' => $body]), $tag)->getStatusCode();
    }

    public function testTheRawPageApiRefusesAFormEvenWhenItsPageIsOpenToWriting()
    {
        $pages = $this->wiki->services->get(PageManager::class);
        $formTag = $this->wiki->services->get(FormManager::class)->getPageTagFromId($this->formId);
        $this->wiki->services->get(AclService::class)->save($formTag, 'write', '*');
        $before = $pages->getOne($formTag, null, false, true)['body'];

        $status = $this->rawSaveAsWriter($formTag, '{"id":"' . $this->formId . '","label":"hijacked"}');

        $this->assertSame(403, $status);
        $this->assertSame($before, $pages->getOne($formTag, null, false, true)['body']);
    }

    public function testTheRawPageApiRefusesAList()
    {
        $pages = $this->wiki->services->get(PageManager::class);
        $lists = $this->wiki->services->get(ListManager::class);
        $listTag = $lists->create('Raw write list', [['id' => 'a', 'label' => 'A', 'children' => []]]);
        $this->wiki->services->get(AclService::class)->save($listTag, 'write', '*');

        try {
            $before = $pages->getOne($listTag, null, false, true)['body'];
            $status = $this->rawSaveAsWriter($listTag, '{"title":"Raw write list","nodes":[{"id":"a","label":"<img src=x onerror=alert(1)>","children":[]}]}');

            $this->assertSame(403, $status);
            $this->assertSame($before, $pages->getOne($listTag, null, false, true)['body']);
        } finally {
            $this->wiki->services->get(AuthController::class)->logout();
            $pages->deleteOrphaned($listTag);
            $this->wiki->services->get(AclService::class)->delete($listTag);
        }
    }

    public function testAnOrdinaryPageIsStillWrittenThroughTheRawPageApi()
    {
        $pages = $this->wiki->services->get(PageManager::class);
        $tag = 'RawWriteOrdinaryPage' . $this->wiki->generateRandomString(8, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
        $this->wiki->services->get(AclService::class)->save($tag, 'write', '*');

        try {
            $status = $this->rawSaveAsWriter($tag, 'plain text');

            $this->assertSame(200, $status);
            $this->assertSame('plain text', $pages->getOne($tag, null, false, true)['body']);
        } finally {
            $pages->deleteOrphaned($tag);
            $this->wiki->services->get(AclService::class)->delete($tag);
        }
    }

    public function testTheTranslationFormOffersOnlyTheFieldsTheWriterMayEdit()
    {
        require_once 'tools/bazar/handlers/TranslateHandler.php';
        $handler = new \YesWiki\Bazar\TranslateHandler();
        $handler->setWiki($this->wiki);
        $fields = (new \ReflectionMethod($handler, 'translatableFields'))->invoke($handler, $this->stored());

        $this->assertArrayHasKey('bf_titre', $fields);
        $this->assertArrayNotHasKey('bf_statut', $fields);
        $this->assertArrayNotHasKey('bf_note', $fields);
    }
}
