<?php

namespace YesWiki\Test\Identity;

use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\GroupManager;
use YesWiki\Identity\Service\ShareLinks;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A share link followed by a visitor without an account, over HTTP. */
class ShareLinksHttpTest extends YesWikiTestCase
{
    private const PAGE = 'ShareLinksHttpPage';
    private const INCLUDED = 'ShareLinksHttpIncluded';

    private string $cookieJar = '';
    private string $address = '';
    private string $id = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookieJar = (string)tempnam(sys_get_temp_dir(), 'share-links-cookies');
        if ($this->get($this->url('PagePrincipale'))['status'] === 0) {
            $this->markTestSkipped('the dev wiki is not being served');
        }
        $services = self::getWiki()->services;
        self::actAs((string)($services->get(GroupManager::class)->getMembers('admins')[0] ?? ''));
        $pages = $services->get(PageManager::class);
        $pages->save(self::INCLUDED, [PageBody::CONTENT => 'secret-de-la-page-incluse'], '', true);
        $pages->save(self::PAGE, [PageBody::CONTENT => 'ancienne-version-a-cacher'], '', true);
        $pages->save(self::PAGE, [PageBody::CONTENT => 'texte-partage {{include page="' . self::INCLUDED . '"}}'], '', true);
        foreach ([self::PAGE, self::INCLUDED] as $tag) {
            $services->get(AclService::class)->saveMany($tag, ['read' => '@admins', 'write' => '@admins']);
        }
        $links = $services->get(ShareLinks::class);
        $this->id = $links->create(self::PAGE, 'http', '1-day')['id'];
        $this->address = $links->address(self::PAGE, $this->id);
        self::actAs(null);
    }

    protected function tearDown(): void
    {
        $services = self::getWiki()->services;
        foreach ([self::PAGE, self::INCLUDED] as $tag) {
            $services->get(PageManager::class)->deleteOrphaned($tag);
            $services->get(TripleStore::class)->delete($tag, ShareLinks::PROPERTY, null, '', '');
        }
        @unlink($this->cookieJar);
        parent::tearDown();
    }

    public function testTheAddressOpensThePageAndOnlyItsCurrentVersion(): void
    {
        $this->assertStringNotContainsString('texte-partage', $this->get($this->url(self::PAGE))['body']);

        $entered = $this->get($this->address);
        $this->assertSame(302, $entered['status']);
        $this->assertSame($this->url(self::PAGE), $entered['headers']['location'] ?? '');

        $page = $this->get($this->url(self::PAGE));
        $this->assertSame(200, $page['status']);
        $this->assertStringContainsString('texte-partage', $page['body']);
        $this->assertStringNotContainsString('secret-de-la-page-incluse', $page['body']);
        $this->assertStringContainsString('noindex', $page['headers']['x-robots-tag'] ?? '');
        $this->assertStringContainsString('no-store', $page['headers']['cache-control'] ?? '');
        $this->assertStringNotContainsString($this->id, $page['body']);

        $revisions = self::getWiki()->services->get(PageManager::class)->getRevisions(self::PAGE);
        $oldest = (string)min([PHP_INT_MAX, ...array_map('intval', array_column($revisions, 'id'))]);
        $screen = $this->get($this->url(self::PAGE . '/revisions'))['body'];
        $this->assertStringContainsString('Un lien de partage ne montre pas l', $screen);
        $this->assertStringNotContainsString('ancienne-version-a-cacher', $screen);
        $this->assertStringNotContainsString('revision=' . $oldest, $screen);
        foreach ([
            $this->withQuery($this->url(self::PAGE), 'revision=' . $oldest),
            $this->withQuery($this->url('api/pages/' . self::PAGE), 'revision=' . $oldest),
        ] as $history) {
            $answer = $this->get($history);
            $this->assertSame(403, $answer['status'], $history);
            $this->assertStringNotContainsString('ancienne-version-a-cacher', $answer['body']);
        }
        $this->assertStringNotContainsString('share-link-new', $this->get($this->url(self::PAGE . '/acls'))['body']);
    }

    public function testARevokedAddressSaysSoWithoutNamingThePage(): void
    {
        $this->get($this->address);
        self::getWiki()->services->get(ShareLinks::class)->revoke(self::PAGE, $this->id);

        $this->assertStringNotContainsString('texte-partage', $this->get($this->url(self::PAGE))['body']);
        $closed = $this->get($this->address);
        $this->assertSame(410, $closed['status']);
        $this->assertStringNotContainsString('texte-partage', $closed['body']);
        $this->assertStringContainsString('no-store', $closed['headers']['cache-control'] ?? '');
    }

    private function url(string $path): string
    {
        return self::getWiki()->services->get(RuntimeConfig::class)['base_url'] . $path;
    }

    private function withQuery(string $url, string $query): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . $query;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function get(string $url): array
    {
        if ($url === '' || $this->cookieJar === '') {
            $this->fail('no address or cookie jar');
        }
        $headers = [];
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $this->cookieJar,
            CURLOPT_COOKIEFILE => $this->cookieJar,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_NOPROXY => '*',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ]);
        $body = curl_exec($curl);

        return ['status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => $headers, 'body' => (string)$body];
    }
}
