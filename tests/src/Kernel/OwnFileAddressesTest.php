<?php

namespace YesWiki\Test\Kernel;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\PageManager;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\OwnFileAddresses;
use YesWiki\Kernel\Service\RequestScope;
use YesWiki\Kernel\Service\WikiSettings;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A file picked on a wiki still shows once the wiki answers at another address. */
class OwnFileAddressesTest extends YesWikiTestCase
{
    private const TAG = 'OwnFileAddressesTestPage';

    private static YesWikiRuntime $wiki;

    public static function setUpBeforeClass(): void
    {
        self::$wiki = self::getWiki();
        require_once 'src/migrations/20261224120000_FileAddressesLoseTheWikisOwn.php';
    }

    protected function tearDown(): void
    {
        self::$wiki->services->get(PageManager::class)->deleteOrphaned(self::TAG);
        self::$wiki->services->get(WikiSettings::class)->store([], ['own_file_test']);
    }

    /** @return array<string, array{string, string, string}> */
    public static function addresses(): array
    {
        return [
            'query address' => ['https://a.test/?', 'https://a.test/?api/files/photo/download', 'yeswiki:api/files/photo/download'],
            'pretty address' => ['https://a.test/', 'https://a.test/api/files/photo/download', 'yeswiki:api/files/photo/download'],
            'in a folder' => ['https://a.test/w/?', '![x](https://a.test/w/?api/files/caf%C3%A9/download&width=3)', '![x](yeswiki:api/files/caf%C3%A9/download&width=3)'],
            'another wiki of the same host' => ['https://a.test/?', 'https://a.test/w/?api/files/photo/download', 'https://a.test/w/?api/files/photo/download'],
            'another host' => ['https://a.test/?', 'https://b.test/?api/files/photo/download', 'https://b.test/?api/files/photo/download'],
            'prose' => ['https://a.test/?', 'GET api/files/photo/download', 'GET api/files/photo/download'],
            'another page' => ['https://a.test/?', 'https://a.test/?PagePrincipale', 'https://a.test/?PagePrincipale'],
        ];
    }

    #[DataProvider('addresses')]
    public function testOnlyTheWikisOwnFilesAreStoredWithoutItsAddress(string $base, string $written, string $stored): void
    {
        self::$wiki->servedAt($base, function () use ($written, $stored): void {
            $this->assertSame($stored, OwnFileAddresses::stored($written));
            $this->assertSame($written, OwnFileAddresses::complete($stored));
        });
    }

    public function testAnAddressWrittenOverHttpOrWithoutItsQuestionMarkIsStillTheWikis(): void
    {
        self::$wiki->servedAt('https://a.test/?', function (): void {
            $this->assertSame('yeswiki:api/files/photo/download', OwnFileAddresses::stored('http://a.test/?api/files/photo/download'));
            $this->assertSame('yeswiki:api/files/photo/download', OwnFileAddresses::stored('https://a.test/api/files/photo/download'));
        });
    }

    public function testAPageAndASettingFollowTheWikiToItsNewAddress(): void
    {
        $address = static fn (string $host): string => "https://{$host}/?api/files/photo/download";
        $body = static fn (string $host): array => ['content' => "Avant\n![x]({$address($host)}) \"après\""];
        self::$wiki->servedAt('https://old.test/?', function () use ($address, $body): void {
            self::$wiki->services->get(PageManager::class)->save(self::TAG, $body('old.test'), '', true, null, PageType::PAGE);
            self::$wiki->services->get(WikiSettings::class)->store(['own_file_test' => $address('old.test')]);
        });
        $this->assertStringNotContainsString('old.test', $this->storedBody());

        self::$wiki->servedAt('https://new.test/?', function () use ($address, $body): void {
            self::$wiki->services->get(RequestScope::class)->startNewRequest();
            $this->assertSame($body('new.test'), self::$wiki->services->get(PageManager::class)->getOne(self::TAG, null, false, true)['body'] ?? null);
            $this->assertSame($address('new.test'), self::$wiki->services->get(WikiSettings::class)->all()['own_file_test']);
            $this->assertStringContainsString($address('new.test'), PageBody::json(PageBody::decode($this->storedBody())));
        });
    }

    public function testTheMigrationRewritesWhatWasStoredBeforeOnce(): void
    {
        self::$wiki->servedAt('https://old.test/?', function (): void {
            $db = self::$wiki->services->get(DbService::class);
            self::$wiki->services->get(PageManager::class)->save(self::TAG, ['content' => 'x'], '', true, null, PageType::PAGE);
            $db->query("UPDATE {$db->prefixTable('pages')} SET body = ? WHERE tag = ?", ['{"content":"https://old.test/?api/files/photo/download https://b.test/?api/files/photo/download"}', self::TAG]);
            $db->query("INSERT INTO {$db->prefixTable('triples')} (resource, property, value) VALUES (?, ?, ?)", [WikiSettings::RESOURCE, 'setting:own_file_test', '"https://old.test/?api/files/photo/download"']);
            self::$wiki->services->get(RequestScope::class)->startNewRequest();

            $migration = new \FileAddressesLoseTheWikisOwn();
            $migration->setServices(self::$wiki->services);
            $migration->setDbService($db);
            $this->assertSame([1, 1], [$migration->contents(), $migration->settings()]);
            $this->assertSame('yeswiki:api/files/photo/download https://b.test/?api/files/photo/download', json_decode($this->storedBody(), true)['content']);
            $this->assertSame([0, 0], [$migration->contents(), $migration->settings()]);
        });
    }

    private function storedBody(): string
    {
        $db = self::$wiki->services->get(DbService::class);

        return (string)$db->scalar("SELECT body FROM {$db->prefixTable('pages')} WHERE tag = ? AND latest = 'Y'", '', [self::TAG]);
    }
}
