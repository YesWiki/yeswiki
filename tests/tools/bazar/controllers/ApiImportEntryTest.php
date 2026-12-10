<?php

namespace YesWiki\Test\Bazar\Controller;

use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use YesWiki\Bazar\Controller\ApiController;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\RequestGuard;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * A line of a CSV import is created as a new entry, with the import rules of its fields.
 */
class ApiImportEntryTest extends YesWikiTestCase
{
    private const TITLE = 'Api Import Entry Adherent';
    private const TEMPLATE = "texte***bf_titre***Nom***60***255*** *** *** ***1***\n"
        . "champs_mail***bf_mail***Email***60***255*** *** *** ***1***\n"
        . "utilisateur_wikini***bf_titre***bf_mail*** *** *** *** *** ***1***\n";

    private $wiki;
    private $entryManager;
    private $formManager;
    private $userManager;
    private string $formId;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->entryManager = $this->wiki->services->get(EntryManager::class);
        $this->formManager = $this->wiki->services->get(FormManager::class);
        $this->userManager = $this->wiki->services->get(UserManager::class);
        $this->wiki->services->get(AuthController::class)->logout();
        $this->formId = $this->formManager->create([
            'bn_label_nature' => 'Api import entry test form',
            'bn_template' => self::TEMPLATE,
            'bn_condition' => '',
        ]);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['utilisateur_wikini']);
        $this->wiki->services->get(AuthController::class)->logout();
        foreach ($this->entryManager->search(['formsIds' => [$this->formId]]) as $entry) {
            $this->entryManager->delete($entry['id_fiche'], true);
            $this->wiki->services->get(AclService::class)->delete($entry['id_fiche']);
        }
        $this->formManager->delete($this->formId);
        foreach ($this->userManager->getAll() as $user) {
            if (str_starts_with($user['name'], 'ApiImportEntry')) {
                $this->userManager->delete($user);
            }
        }
        $this->wiki->request->request->replace([]);
    }

    public function testAnImportedLineCreatesItsAccountWithoutARepeatedPassword()
    {
        $response = $this->import([
            'bf_titre' => self::TITLE,
            'bf_mail' => 'api.import.entry@example.com',
            'mot_de_passe_wikini' => 'a-long-enough-password',
        ]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertNotEmpty($this->userManager->getOneByName('ApiImportEntryAdherent'));
        $this->assertCount(1, $this->entryManager->search(['formsIds' => [$this->formId]]));
    }

    public function testImportingAnAccountLeavesTheImporterConnectedWithTheSameToken()
    {
        $token = $this->wiki->services->get(RequestGuard::class)->token();
        $authController = $this->wiki->services->get(AuthController::class);
        $this->userManager->create(['name' => 'ApiImportEntryImporter', 'email' => 'api.import.importer@example.com', 'password' => 'a-long-enough-password']);
        $authController->login($this->userManager->getOneByName('ApiImportEntryImporter'));
        $session = $_SESSION;

        $this->import([
            'bf_titre' => self::TITLE,
            'bf_mail' => 'api.import.entry@example.com',
            'mot_de_passe_wikini' => 'a-long-enough-password',
        ]);

        $this->assertSame('ApiImportEntryImporter', $authController->getLoggedUserName());
        $this->assertEquals($session, $_SESSION);
        $this->assertTrue($this->wiki->services->get(CsrfTokenManager::class)->isTokenValid(new CsrfToken(RequestGuard::TOKEN_ID, $token)));
        $entries = $this->entryManager->search(['formsIds' => [$this->formId]]);
        $this->assertSame('ApiImportEntryAdherent', $this->wiki->GetPageOwner(array_key_first($entries)));
    }

    public function testAnImportedLineNeverOverwritesTheEntryHoldingItsTag()
    {
        $existing = $this->entryManager->create($this->formId, [
            'antispam' => 1,
            'bf_titre' => 'Api import entry existing',
            'bf_mail' => 'api.import.existing@example.com',
            'mot_de_passe_wikini' => 'a-long-enough-password',
            'mot_de_passe_repete_wikini' => 'a-long-enough-password',
        ]);
        unset($GLOBALS['utilisateur_wikini']);

        $this->import([
            'id_fiche' => $existing['id_fiche'],
            'bf_titre' => self::TITLE,
            'bf_mail' => 'api.import.entry@example.com',
            'mot_de_passe_wikini' => 'a-long-enough-password',
        ]);

        $this->assertSame('Api import entry existing', $this->entryManager->getOne($existing['id_fiche'], false, null, false, true)['bf_titre']);
        $this->assertCount(2, $this->entryManager->search(['formsIds' => [$this->formId]]));
    }

    private function import(array $entry)
    {
        $this->wiki->request->request->replace($entry + ['antispam' => 1]);

        return $this->wiki->services->get(ApiController::class)->importEntry($this->formId);
    }
}
