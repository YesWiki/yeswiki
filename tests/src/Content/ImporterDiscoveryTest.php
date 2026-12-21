<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\Depends;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\ListManager;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Import\Service\Importer;
use YesWiki\Import\Service\ImporterManager;
use YesWiki\Import\Service\YesWikiToYesWikiImporter;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** How an importer is found, and how a data source is configured. */
class ImporterDiscoveryTest extends YesWikiTestCase
{
    public function testWikiExisting(): YesWikiRuntime
    {
        $wiki = $this->getWiki();
        $this->assertTrue($wiki->services->has(YesWikiRuntime::class));

        return $wiki->services->get(YesWikiRuntime::class);
    }

    #[Depends('testWikiExisting')]
    public function testCoreImportersAreDiscoverable(YesWikiRuntime $wiki): void
    {
        $importers = $wiki->services->get(ImporterManager::class)->getAvailableImporters();

        foreach (['Rss', 'Imap', 'YesWikiList', 'YesWikiToYesWiki'] as $name) {
            $this->assertArrayHasKey($name, $importers, "the $name importer is not discoverable");
        }
        $this->assertSame(YesWikiToYesWikiImporter::class, $importers['YesWikiToYesWiki']);
    }

    #[Depends('testWikiExisting')]
    public function testSomethingElseCalledAnImporterIsNotOffered(YesWikiRuntime $wiki): void
    {
        $container = new class extends Container {
            public function getServiceIds(): array
            {
                return [YesWikiToYesWikiImporter::class, SealImporter::class, 'some.plain.importer'];
            }
        };
        $importerManager = $this->managerWith($wiki, $container);

        $this->assertSame(['YesWikiToYesWiki'], array_keys($importerManager->getAvailableImporters()));
    }

    #[Depends('testWikiExisting')]
    public function testAdminInputBecomesADataSource(YesWikiRuntime $wiki): void
    {
        $options = $wiki->services->get(ImporterManager::class)->optionsFromInput('YesWikiToYesWiki', [
            'options' => [
                'url' => 'https://remote.example.org/?api/forms/12/entries/json',
                'auth_user' => 'admin',
                'auth_password' => 'secret',
                'syncMode' => 'allow_local',
            ],
            'name' => ' Annuaire ',
            'every' => '1440',
            'formId' => '12',
            'fieldsMapping' => ['bf_titre' => 'bf_titre', 'bf_lieu' => ''],
        ]);

        $this->assertSame('https://remote.example.org', $options['url']);
        $this->assertSame('12', $options['remoteFormId']);
        $this->assertSame(['user' => 'admin', 'password' => 'secret'], $options['auth']);
        $this->assertSame('Annuaire', $options['name']);
        $this->assertTrue($options['syncOnMaintenance']);
        $this->assertSame(1440, $options['syncIntervalInMin']);
        $this->assertSame(['bf_titre' => 'bf_titre'], $options['fieldsMapping']);
    }

    #[Depends('testWikiExisting')]
    public function testASourceSyncedByHandIsNotScheduled(YesWikiRuntime $wiki): void
    {
        $options = $wiki->services->get(ImporterManager::class)->optionsFromInput('Rss', [
            'options' => ['url' => 'https://example.org/feed'],
            'every' => '',
            'formId' => '3',
        ]);

        $this->assertFalse($options['syncOnMaintenance']);
        $this->assertArrayNotHasKey('syncIntervalInMin', $options);
    }

    #[Depends('testWikiExisting')]
    public function testAPasswordLeftEmptyStaysTheStoredOneAndGoesWithItsUser(YesWikiRuntime $wiki): void
    {
        $manager = $wiki->services->get(ImporterManager::class);
        $url = 'https://remote.example.org/?api/forms/12/entries/json';
        $stored = ['auth' => ['user' => 'admin', 'password' => 'secret']];

        $kept = $manager->optionsFromInput('YesWikiToYesWiki', ['options' => ['url' => $url, 'auth_user' => 'admin', 'auth_password' => '']], $stored);
        $dropped = $manager->optionsFromInput('YesWikiToYesWiki', ['options' => ['url' => $url, 'auth_user' => '', 'auth_password' => '']], $stored);

        $this->assertSame($stored['auth'], $kept['auth']);
        $this->assertArrayNotHasKey('auth', $dropped);
        $this->assertSame('secret', $manager->optionsFromInput('Imap', ['options' => ['imap_password' => '']], ['imap_password' => 'secret'])['imap_password']);
    }

    /** An importer an extension brings is asked what it makes of an address, like the wiki's own. */
    #[Depends('testWikiExisting')]
    public function testEachImporterSaysWhatAnAddressOffersIt(YesWikiRuntime $wiki): void
    {
        $manager = $this->managerWith($wiki, new class extends Container {
            public function getServiceIds(): array
            {
                return [ParrotImporter::class];
            }
        });

        $this->assertSame(['Parrot' => ['https://parrot.example/feed' => 'Coco']], $manager->recognise('https://parrot.example'));
        $this->assertSame([], $manager->recognise('https://cat.example'));
        $this->assertSame(['titles' => ['one', 'two'], 'total' => 3], $manager->preview(['importer' => 'Parrot'], 2));
        $this->assertNull($manager->problemWith(['importer' => 'Parrot']));
        $this->assertNotNull($manager->problemWith(['importer' => 'Gone']));
    }

    #[Depends('testWikiExisting')]
    public function testAWikiOffersItsFormsWhateverThePageThatWasPasted(YesWikiRuntime $wiki): void
    {
        $manager = $this->createStub(ImporterManager::class);
        $manager->method('curl')->willReturnCallback(static fn (string $url): string => $url === 'https://wiki.example/sub/?api/forms'
            ? '{"2":{"bn_id_nature":"2","bn_label_nature":"Agenda"},"7":{"id":"7","label":"Annuaire"},"900":{"id":"900","label":"Pages","content_type":"page"}}'
            : '<html>');
        $services = new Container();
        $services->set(ImporterManager::class, $manager);
        $entries = static fn (int $form): string => "https://wiki.example/sub/?api/forms/{$form}/entries/json";

        foreach (['https://wiki.example/sub/', 'https://wiki.example/sub/?PagePrincipale', 'https://wiki.example/sub/PagePrincipale'] as $address) {
            $this->assertSame([$entries(2) => 'Agenda', $entries(7) => 'Annuaire'], YesWikiToYesWikiImporter::recognise($address, $services), $address);
        }
        $this->assertSame([$entries(7) => 'Annuaire'], YesWikiToYesWikiImporter::recognise($entries(7), $services));
        $this->assertSame([], YesWikiToYesWikiImporter::recognise('https://blog.example/', $services));
    }

    private function managerWith(YesWikiRuntime $wiki, Container $container): ImporterManager
    {
        return new ImporterManager(
            $wiki->services->get(ParameterBagInterface::class),
            $container,
            $wiki->services->get(EntryManager::class),
            $wiki->services->get(FormManager::class),
            $wiki->services->get(ListManager::class),
            $wiki->services->get(\YesWiki\Files\Service\Storage::class),
            $wiki->services->get(\YesWiki\Kernel\Service\PinnedFetcher::class),
            $wiki->services->get(\YesWiki\Kernel\Service\SsrfUrlValidator::class),
        );
    }
}

/** Stands in for fulltextsearch's SealImporter: named like one, unrelated to a data source. */
class SealImporter
{
}

/** An extension's importer: it knows one address. */
class ParrotImporter extends Importer
{
    public static function recognise(string $address, ContainerInterface $services): array
    {
        return $address === 'https://parrot.example' ? [$address . '/feed' => 'Coco'] : [];
    }

    public function getData(): mixed
    {
        return [['title' => 'one'], ['bf_titre' => 'two'], ['title' => 'three']];
    }
}
