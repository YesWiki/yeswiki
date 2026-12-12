<?php

namespace YesWiki\Test\Content;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use YesWiki\Content\Api\EntryApiController;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A line of a CSV import is created as a new entry, with the import rules of its fields, by whoever may import. */
class ImportedLineApiTest extends YesWikiTestCase
{
    private const PREFIX = 'ImportedLineApi';
    private const TITLE = 'Imported Line Api Adherent';
    private const PASSWORD = 'a-long-enough-Passw0rd';

    private string $formId;

    protected function setUp(): void
    {
        parent::setUp();
        $forms = $this->getWiki()->services->get(FormManager::class);
        $this->formId = (string)$forms->findNewId();
        $forms->create([
            'id' => $this->formId,
            'label' => 'Imported line api test form',
            'template' => json_encode([
                ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Nom', 'required' => '1'],
                ['type' => 'champs_mail', 'name' => 'bf_mail', 'label' => 'Email', 'required' => '1'],
            ]),
            'condition' => '',
            'entry_creates_user' => ['name_field' => 'bf_titre', 'email_field' => 'bf_mail'],
        ]);
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        $services->get(AuthenticationService::class)->logout();
        foreach ($services->get(EntryManager::class)->search(['formsIds' => [$this->formId]], false, false) as $entry) {
            $services->get(EntryManager::class)->delete($entry['tag'], true);
            $services->get(AclService::class)->delete($entry['tag']);
        }
        $services->get(FormManager::class)->delete($this->formId);
        foreach ($services->get(UserManager::class)->getAll() as $user) {
            if (str_starts_with($user['name'], self::PREFIX)) {
                $services->get(UserManager::class)->delete($user);
            }
        }
        $services->get(CurrentRequest::class)->get()->request->replace([]);
        parent::tearDown();
    }

    private function signInAsAdmin(): void
    {
        $services = $this->getWiki()->services;
        $acl = $services->get(AclService::class);
        $admin = current(array_filter($services->get(UserManager::class)->getAll(), static fn ($user) => $acl->isAdmin($user['name'])));
        $this->assertNotFalse($admin, 'needs an admin on this wiki');
        $services->get(AuthenticationService::class)->login($admin);
    }

    /** @param array<string, mixed> $line */
    private function import(array $line): int
    {
        $services = $this->getWiki()->services;
        $services->get(CurrentRequest::class)->get()->request->replace($line + ['antispam' => 1]);

        return $services->get(EntryApiController::class)->importEntry($this->formId)->getStatusCode();
    }

    /** @return list<array<string, mixed>> */
    private function entries(): array
    {
        return array_values($this->getWiki()->services->get(EntryManager::class)->search(['formsIds' => [$this->formId]], false, false));
    }

    public function testAnImportedLineCreatesItsAccountWithoutARepeatedPassword(): void
    {
        $this->signInAsAdmin();

        $status = $this->import(['bf_titre' => self::TITLE, 'bf_mail' => 'imported.line.api@example.com', 'mot_de_passe_wikini' => self::PASSWORD]);

        $this->assertSame(201, $status);
        $this->assertNotEmpty($this->getWiki()->services->get(UserManager::class)->getOneByName('ImportedLineApiAdherent'));
        $this->assertCount(1, $this->entries());
    }

    public function testAnImportedLineNeverOverwritesTheEntryHoldingItsTag(): void
    {
        $this->signInAsAdmin();
        $this->import(['bf_titre' => 'Imported Line Api Existing', 'bf_mail' => 'imported.line.existing@example.com', 'mot_de_passe_wikini' => self::PASSWORD]);
        $existing = $this->entries()[0];

        $this->import(['tag' => $existing['tag'], 'bf_titre' => self::TITLE, 'bf_mail' => 'imported.line.api@example.com', 'mot_de_passe_wikini' => self::PASSWORD]);

        $kept = $this->getWiki()->services->get(EntryManager::class)->getOne($existing['tag'], false, null, false, true);
        $this->assertSame('Imported Line Api Existing', $kept['bf_titre'] ?? null);
        $this->assertCount(2, $this->entries());
    }

    public function testAnAccountThatMayNotImportIsRefused(): void
    {
        $services = $this->getWiki()->services;
        if (!$services->get(UserManager::class)->getOneByName(self::PREFIX . 'Member')) {
            $services->get(UserManager::class)->create(self::PREFIX . 'Member', 'imported.line.member@example.com', self::PASSWORD);
        }
        $services->get(AuthenticationService::class)->login(self::requireUser($services->get(UserManager::class)->getOneByName(self::PREFIX . 'Member')));

        $this->expectException(AccessDeniedHttpException::class);
        $this->import(['bf_titre' => self::TITLE, 'bf_mail' => 'imported.line.api@example.com', 'mot_de_passe_wikini' => self::PASSWORD]);
    }

    public function testImportingAnAccountLeavesTheImporterConnectedAndGivesTheEntryToTheNewAccount(): void
    {
        $this->signInAsAdmin();
        $services = $this->getWiki()->services;
        $auth = $services->get(AuthenticationService::class);
        $importer = $auth->getLoggedUserName();
        $signedIn = (new \ReflectionProperty(AuthenticationService::class, 'signedIn'))->getValue($auth);

        $this->import(['bf_titre' => self::TITLE, 'bf_mail' => 'imported.line.api@example.com', 'mot_de_passe_wikini' => self::PASSWORD]);

        $this->assertSame($importer, $auth->getLoggedUserName());
        $this->assertSame($signedIn, (new \ReflectionProperty(AuthenticationService::class, 'signedIn'))->getValue($auth), 'the importer\'s sign-in, its lifetime included, is left as it was');
        $this->assertSame('ImportedLineApiAdherent', $services->get(PageManager::class)->getOwner($this->entries()[0]['tag']));
    }
}
