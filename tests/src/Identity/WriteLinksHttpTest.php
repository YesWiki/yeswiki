<?php

namespace YesWiki\Test\Identity;

use AltchaOrg\Altcha\Algorithm\Pbkdf2;
use AltchaOrg\Altcha\Altcha;
use AltchaOrg\Altcha\Challenge;
use AltchaOrg\Altcha\Payload;
use AltchaOrg\Altcha\SolveChallengeOptions;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\GroupManager;
use YesWiki\Identity\Service\ShareCredits;
use YesWiki\Identity\Service\ShareLinks;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A visitor without an account edits through a write link, over HTTP. */
class WriteLinksHttpTest extends YesWikiTestCase
{
    private const PAGE = 'WriteLinksHttpPage';
    private const ENTRY = 'WriteLinksHttpEntry';
    private const FORM_ID = '999974';

    private string $cookieJar = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookieJar = (string)tempnam(sys_get_temp_dir(), 'write-links-cookies');
        if ($this->request($this->url('PagePrincipale'))['status'] === 0) {
            $this->markTestSkipped('the dev wiki is not being served');
        }
        $services = self::getWiki()->services;
        self::actAs((string)($services->get(GroupManager::class)->getMembers('admins')[0] ?? ''));
        $services->get(PageManager::class)->save(self::PAGE, [PageBody::CONTENT => 'texte-de-depart'], '', true);
        $services->get(AclService::class)->saveMany(self::PAGE, ['read' => '@admins', 'write' => '@admins']);
    }

    protected function tearDown(): void
    {
        $services = self::getWiki()->services;
        $db = $services->get(DbService::class);
        $files = $db->loadAll(
            "SELECT DISTINCT tag FROM {$db->prefixTable('pages')} WHERE type = 'file' AND {$db->jsonAsText('body')} LIKE ?",
            ['%"' . self::PAGE . '"%']
        );
        self::actAs(self::adminName());
        foreach ($files as $file) {
            $services->get(FileManager::class)->delete((string)$file['tag']);
        }
        foreach ([self::PAGE, self::ENTRY] as $tag) {
            $services->get(PageManager::class)->deleteOrphaned($tag);
        }
        if ($services->get(FormManager::class)->getOne(self::FORM_ID)) {
            $services->get(FormManager::class)->delete(self::FORM_ID);
        }
        self::actAs(null);
        @unlink($this->cookieJar);
        parent::tearDown();
    }

    public function testAVisitorEditsUnderANameShownAsUnverified(): void
    {
        $this->follow(self::PAGE, ShareLinks::WRITE);
        $this->assertStringContainsString('link-edit', $this->request($this->url(self::PAGE))['body']);

        $editor = $this->request($this->url(self::PAGE . '/edit'))['body'];
        $this->assertStringContainsString('name="share_author"', $editor);
        $this->assertStringNotContainsString('layout_shown', $editor);
        $this->assertStringNotContainsString('link-deletepage', $editor);

        $nameless = $this->save(self::PAGE, ['body' => 'texte-sans-nom']);
        $this->assertStringContainsString('texte-sans-nom', $nameless['body']);
        $this->assertSame('texte-de-depart', $this->stored(self::PAGE)[PageBody::CONTENT]);

        $saved = $this->save(self::PAGE, ['body' => 'texte-de-camille', 'share_author' => 'Camille', 'layout_shown' => '1', 'navbar' => 'none', 'lang' => 'en']);
        $this->assertSame(302, $saved['status'], $saved['body']);
        $this->assertSame('texte-de-camille', $this->stored(self::PAGE)[PageBody::CONTENT]);

        $row = $this->row(self::PAGE);
        $this->assertNotSame('Camille', $row['user']);
        $this->assertStringNotContainsString('navbar', (string)$row['metadata']);
        $this->assertStringContainsString('@admins', (string)$row['metadata']);
        $this->assertSame(
            'Camille (non vérifié), via le lien « relecture »',
            self::getWiki()->services->get(ShareCredits::class)->author(self::PAGE, (int)$row['id'], (string)$row['user'])
        );
        $this->assertStringContainsString('value="Camille"', $this->request($this->url(self::PAGE . '/edit'))['body']);
    }

    public function testTheLinkGivesNothingButEditing(): void
    {
        $this->follow(self::PAGE, ShareLinks::WRITE);
        $this->save(self::PAGE, ['body' => 'deuxieme-texte', 'share_author' => 'Camille']);
        $services = self::getWiki()->services;
        $revisions = array_map('intval', array_column($services->get(PageManager::class)->getRevisions(self::PAGE), 'id'));

        $this->request($this->url(self::PAGE . '/deletepage'), ['confirme' => 'oui']);
        $this->request($this->url(self::PAGE . '/acls'), ['read_acl' => '*', 'write_acl' => '*', 'newowner' => 'Camille']);
        $this->request($this->url(self::PAGE . '/acls'), ['share_link_action' => 'create', 'duration' => 'never', 'share_link_type' => 'write']);
        $this->request($this->url(self::PAGE . '/revisions'), ['restoreRevisionId' => (string)min([PHP_INT_MAX, ...$revisions])]);
        $this->request($this->url('api/pages/' . self::PAGE), ['body' => 'par-l-api', 'share_author' => 'Camille']);

        $this->assertSame('deuxieme-texte', $this->stored(self::PAGE)[PageBody::CONTENT]);
        $this->assertStringContainsString('@admins', (string)$this->row(self::PAGE)['metadata']);
        $this->assertStringNotContainsString('Camille', (string)$this->row(self::PAGE)['owner']);
        $this->assertCount(1, $this->freshLinks(self::PAGE));
    }

    public function testAReadLinkDoesNotOpenTheEditor(): void
    {
        $this->follow(self::PAGE, ShareLinks::READ);

        $this->assertStringNotContainsString('id="ACEditor"', $this->request($this->url(self::PAGE . '/edit'))['body']);
        $refused = $this->request($this->url(self::PAGE . '/edit'), ['submit' => 'Sauver', 'body' => 'intrus', 'share_author' => 'Camille']);
        $this->assertStringContainsString('intrus', $refused['body']);
        $this->assertSame('texte-de-depart', $this->stored(self::PAGE)[PageBody::CONTENT]);
    }

    public function testASaveAfterTheLinkIsRevokedGivesTheTextBack(): void
    {
        $id = $this->follow(self::PAGE, ShareLinks::WRITE);
        $form = $this->fields($this->request($this->url(self::PAGE . '/edit'))['body'], 'ACEditor');
        self::getWiki()->services->get(ShareLinks::class)->revoke(self::PAGE, $id);

        foreach (['/edit', '/editiframe'] as $handler) {
            $refused = $this->request($this->url(self::PAGE . $handler), ['submit' => $form['submit'] ?? 'Sauver', 'body' => 'a-ne-pas-<b>perdre</b>', 'share_author' => 'Camille'] + $form);
            $this->assertStringContainsString('a-ne-pas-&lt;b&gt;perdre&lt;/b&gt;</textarea>', $refused['body'], $handler);
        }
        $this->assertSame('texte-de-depart', $this->stored(self::PAGE)[PageBody::CONTENT]);
    }

    public function testAnImageCanBeAddedWhileEditing(): void
    {
        $picture = (string)tempnam(sys_get_temp_dir(), 'write-link');
        file_put_contents($picture, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $upload = fn (): array => $this->request($this->url('api/files'), ['pageTag' => self::PAGE, 'upFile' => new \CURLFile($picture, 'image/png', 'write-link.png')]);

        $this->assertNotSame(201, $upload()['status']);
        $this->follow(self::PAGE, ShareLinks::WRITE);
        $added = $upload();
        @unlink($picture);

        $this->assertSame(201, $added['status'], $added['body']);
        $tag = (string)(json_decode($added['body'], true)['tag'] ?? '');
        $this->assertNotSame('', $tag);
        $this->assertSame(200, $this->request($this->url('api/files/' . $tag . '/download'))['status']);
    }

    public function testARestrictedFieldOfAnEntryKeepsItsValue(): void
    {
        $services = self::getWiki()->services;
        $services->get(FormManager::class)->create([
            'id' => self::FORM_ID,
            'label' => 'Write links form',
            'entry_title_template' => '{{bf_titre}}',
            'template' => "texte***bf_titre***Titre***60***255*** *** ***text***1*** *** *** * *** * *** *** *** ***\n"
                . 'texte***bf_reserve***Réservé***60***255*** *** ***text***0*** *** *** * *** @admins *** *** *** ***',
        ]);
        $services->get(EntryManager::class)->create(self::FORM_ID, ['tag' => self::ENTRY, 'bf_titre' => 'Avant', 'bf_reserve' => 'valeur-gardee', 'antispam' => 1]);
        $services->get(AclService::class)->saveMany(self::ENTRY, ['read' => '@admins', 'write' => '@admins']);
        $before = $this->stored(self::ENTRY);
        $this->assertSame('valeur-gardee', $before['bf_reserve'] ?? null);
        $this->follow(self::ENTRY, ShareLinks::WRITE);

        $this->saveEntry(['bf_reserve' => 'ecrase', 'share_author' => '']);
        $this->assertSame($before['title'] ?? null, $this->stored(self::ENTRY)['title'] ?? null);

        $saved = $this->saveEntry(['bf_reserve' => 'ecrase', 'share_author' => 'Camille']);
        $after = $this->stored(self::ENTRY);
        $this->assertSame(302, $saved['status'], $saved['body']);
        $this->assertSame('Apres', $after['bf_titre'] ?? $after['title'] ?? null);
        $this->assertSame('valeur-gardee', $after['bf_reserve'] ?? null);
        $this->assertArrayNotHasKey('share_author', $after);
    }

    public function testThePurgeForgetsTheCreditsOfDeletedRevisions(): void
    {
        $credits = self::getWiki()->services->get(ShareCredits::class);
        $edit = ['name' => 'Camille', 'link' => 'x', 'link_name' => ''];
        $credits->record(self::PAGE, 2000000001, $edit);
        $credits->record(self::PAGE, 2000000002, $edit);

        $credits->forget([2000000001]);

        $this->assertNull($credits->creditOf(self::PAGE, 2000000001, '127.0.0.1'));
        $this->assertSame('Camille (non vérifié), via un lien de partage', $credits->creditOf(self::PAGE, 2000000002, '127.0.0.1'));
    }

    /** Creates a link, opens it as a visitor and returns its id. */
    private function follow(string $tag, string $type): string
    {
        $links = self::getWiki()->services->get(ShareLinks::class);
        $id = $links->create($tag, 'relecture', '1-day', '', $type)['id'];
        $this->assertSame(302, $this->request($links->address($tag, $id))['status']);

        return $id;
    }

    /**
     * @param array<string, string> $values
     *
     * @return array{status: int, body: string}
     */
    private function save(string $tag, array $values): array
    {
        $form = $this->fields($this->request($this->url($tag . '/edit'))['body'], 'ACEditor');
        sleep(4);

        return $this->request($this->url($tag . '/edit'), $values + ['submit' => $this->saveValue()] + $form);
    }

    /**
     * @param array<string, string> $values
     *
     * @return array{status: int, body: string}
     */
    private function saveEntry(array $values): array
    {
        $form = $this->fields($this->request($this->url(self::ENTRY . '/edit'))['body'], 'bazar-form-' . self::FORM_ID);
        $this->assertArrayHasKey('share_author', $form);
        $this->assertArrayNotHasKey('bf_reserve', $form);
        sleep(4);

        return $this->request($this->url(self::ENTRY . '/edit'), $values + [array_key_exists('bf_titre', $form) ? 'bf_titre' : 'title' => 'Apres', 'valider' => '1'] + $form);
    }

    private function saveValue(): string
    {
        return \YesWiki\Identity\Service\InputFilter::EDIT_PAGE_SUBMIT_VALUE;
    }

    /** @return array<string, string> the values a browser would post from a form */
    private function fields(string $html, string $formId): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $found = [];
        $inputs = (new \DOMXPath($document))->query('//form[@id="' . $formId . '"]//*[self::input or self::textarea][@name]');
        foreach ($inputs === false ? [] : $inputs as $input) {
            if ($input instanceof \DOMElement && !in_array($input->getAttribute('type'), ['submit', 'checkbox', 'radio', 'file'], true)) {
                $found[$input->getAttribute('name')] = $input->tagName === 'textarea' ? $input->textContent : $input->getAttribute('value');
            }
        }
        $widgets = $document->getElementsByTagName('altcha-widget');
        foreach ($widgets as $widget) {
            $challenge = Challenge::fromArray(json_decode($widget->getAttribute('challenge'), true));
            $solution = (new Altcha('unused'))->solveChallenge(new SolveChallengeOptions(algorithm: new Pbkdf2(), challenge: $challenge));
            $this->assertNotNull($solution);
            $found[$widget->getAttribute('name')] = (new Payload($challenge, $solution))->toBase64();
        }
        $this->assertNotSame([], $found, 'the form ' . $formId . ' is on the page');

        return $found;
    }

    /** @return array<string, mixed> */
    private function row(string $tag): array
    {
        $db = self::getWiki()->services->get(DbService::class);

        return $db->loadSingle('SELECT * FROM ' . $db->prefixTable('pages') . " WHERE tag = ? AND latest = 'Y'", [$tag]) ?? [];
    }

    /** @return array<string, mixed> */
    private function stored(string $tag): array
    {
        return PageBody::decode($this->row($tag)['body'] ?? '');
    }

    /** @return list<array<string, mixed>> */
    private function freshLinks(string $tag): array
    {
        $db = self::getWiki()->services->get(DbService::class);

        return $db->loadAll('SELECT * FROM ' . $db->prefixTable('triples') . ' WHERE resource = ? AND property = ?', [$tag, ShareLinks::PROPERTY]);
    }

    private function url(string $path): string
    {
        return self::getWiki()->services->get(RuntimeConfig::class)['base_url'] . $path;
    }

    /**
     * @param array<string, mixed>|null $post
     *
     * @return array{status: int, body: string}
     */
    private function request(string $url, ?array $post = null): array
    {
        if ($url === '' || $this->cookieJar === '') {
            $this->fail('no address or cookie jar');
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $this->cookieJar,
            CURLOPT_COOKIEFILE => $this->cookieJar,
            CURLOPT_HTTPHEADER => ['Accept-Language: fr'],
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_NOPROXY => '*',
        ]);
        if ($post !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $post);
        }
        $body = curl_exec($curl);

        return ['status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => (string)$body];
    }
}
