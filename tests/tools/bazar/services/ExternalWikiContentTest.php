<?php

namespace YesWiki\Test\Bazar\Service;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Bazar\Controller\EntryController;
use YesWiki\Bazar\Field\OldField;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\ExternalBazarService;
use YesWiki\Bazar\Service\ExternalContentCleaner;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Bazar\Service\SsrfUrlValidator;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\ImportService;
use YesWiki\Core\Service\TemplateEngine;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * Forms and entries read from another wiki never run script here nor change how local entries are shown.
 */
class ExternalWikiContentTest extends YesWikiTestCase
{
    private $wiki;
    private $formManager;
    private $external;
    private $server;
    private string $url;
    private array $cacheFiles;
    private array $formIds = [];
    private string $unusedFormId;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $services = $this->wiki->services;
        $services->get(AuthController::class)->logout();
        $this->formManager = $services->get(FormManager::class);
        $this->unusedFormId = (string)($this->formManager->findNewId() + 5000);
        $this->cacheFiles = glob('cache/ExternalBazarServiceCache_*');
        $this->startServer();

        $validator = $this->createStub(SsrfUrlValidator::class);
        $validator->method('curlPin')->willReturn([CURLOPT_PROXY => '']);
        $importService = $this->createStub(ImportService::class);
        $importService->method('extractBaseUrlAndRootPage')->willReturn([$this->url, 'PagePrincipale', false]);
        $this->external = new ExternalBazarService(
            $this->wiki,
            $services->get(ParameterBagInterface::class),
            $this->formManager,
            $services->get(EntryManager::class),
            $importService,
            $validator,
            $services->get(ExternalContentCleaner::class)
        );
    }

    protected function tearDown(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        foreach ($this->formIds as $formId) {
            $this->formManager->delete($formId);
        }
        $this->formManager->forgetCaches();
        array_map('unlink', array_diff(glob('cache/ExternalBazarServiceCache_*'), $this->cacheFiles));
    }

    public function testARemoteFormNeverTakesThePlaceOfALocalOne()
    {
        $formId = $this->formManager->create([
            'bn_label_nature' => 'External wiki content test form',
            'bn_template' => implode("\n", [
                'texte***bf_titre***Titre***60***255*** *** ***text***1*** *** *** * *** * *** *** *** ***',
                'champs_mail***bf_mail***Mail***60***@admins*** ***form*** *** ***0*** *** * *** * *** *** *** ***',
                'texte***bf_secret***Secret***60***255*** *** ***text*** *** *** *** @admins *** * *** *** *** ***',
            ]),
            'bn_condition' => '',
        ]);
        $this->formIds[] = $formId;
        $entry = ['id_fiche' => 'LocalEntry', 'id_typeannonce' => $formId, 'bf_titre' => 'Local', 'bf_mail' => 'hidden@example.com', 'bf_secret' => 'local secret', 'date_creation_fiche' => '2026-01-01 00:00:00', 'date_maj_fiche' => '2026-01-01 00:00:00'];

        $this->external->getForms([['url' => $this->url, 'id' => '1', 'localFormId' => (string)$formId]]);

        $this->assertSame('External wiki content test form', $this->formManager->getOne($formId)['bn_label_nature']);
        $html = $this->wiki->services->get(EntryController::class)->view($entry);
        $this->assertStringContainsString('Local', $html);
        $this->assertStringNotContainsString('hidden@example.com', $html);
        $this->assertStringNotContainsString('local secret', $html);
    }

    public function testARemoteFormCannotNameAPhpFunction()
    {
        $form = current($this->remoteForms());

        $this->assertNotContains(OldField::class, array_map('get_class', $form['prepared']));
        $this->assertCount(8, $form['prepared']);
    }

    public function testARemoteEntryIsShownWithoutItsScripts()
    {
        $forms = $this->remoteForms();
        $entries = $this->remoteEntries($forms);

        $this->assertSame(['RemoteEntry'], array_column($entries, 'id_fiche'));
        $this->assertSame('', $entries[0]['imagebf_image']);
        $this->assertNull($entries[0]['bf_lien']);
        $html = $this->wiki->services->get(EntryController::class)->view($entries[0]);
        $this->assertStringContainsString('Remote title', $html);
        $this->assertStringContainsString('<b>kept label</b>', $html);
        $this->assertStringContainsString('src="https://example.com/a.png"', $html);
        $this->assertStringContainsString('<b>kept bold</b>', $html);
        $this->assertNoScript($html);
    }

    public function testListTemplatesShowARemoteEntryWithoutItsScripts()
    {
        $forms = $this->remoteForms();
        $entries = $this->remoteEntries($forms);
        $entries[0]['imagebf_image'] = "x'+alert(1)+'.png";
        foreach (['liste_accordeon.tpl.html', 'liste_liens.tpl.html', 'liste_liens_date.tpl.html', 'carousel.tpl.html', 'trombinoscope.twig'] as $template) {
            $html = $this->wiki->services->get(TemplateEngine::class)->render("@bazar/{$template}", [
                'fiches' => $entries,
                'forms' => $forms,
                'info_res' => '',
                'pager_links' => '',
                'params' => ['nbbazarliste' => 1, 'color' => '', 'colorfield' => '', 'icon' => '', 'iconfield' => '', 'class' => '', 'barregestion' => false],
            ]);

            $this->assertStringContainsString('Remote title', $html, $template);
            $this->assertNoScript($html);
        }
    }

    private function assertNoScript(string $html): void
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $found = [];
        foreach ((new \DOMXPath($document))->query('//@*') as $attribute) {
            $isHandler = str_starts_with($attribute->name, 'on') && str_contains($attribute->value, 'alert(1)');
            $isFallbackImage = $attribute->name === 'onerror' && preg_match('/^this\.onerror=null;this\.src="[^"]*"$/', $attribute->value);
            if (($isHandler && !$isFallbackImage) || str_starts_with($attribute->value, 'javascript:')) {
                $found[] = "{$attribute->name}={$attribute->value}";
            }
        }
        $this->assertSame([], $found);
    }

    private function remoteForms(): array
    {
        return $this->external->getForms([['url' => $this->url, 'id' => '1', 'localFormId' => $this->unusedFormId]]);
    }

    private function remoteEntries(array $forms): array
    {
        return $this->external->getEntries([
            'idtypeannonce' => ['locals' => [], 'externals' => [['url' => $this->url, 'id' => '1', 'localFormId' => $this->unusedFormId]]],
            'forms' => $forms,
        ]);
    }

    private function startServer(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        $this->url = "http://{$address}";
        $null = ['file', '/dev/null', 'w'];
        $this->server = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/external-wiki-fixture/server.php'], [1 => $null, 2 => $null], $pipes);
        for ($try = 0; $try < 100 && !($socket = @fsockopen('tcp://' . $address)); $try++) {
            usleep(50000);
        }
        $this->assertNotFalse($socket, 'the fixture server did not start');
        fclose($socket);
    }
}
