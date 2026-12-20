<?php

namespace YesWiki\Test\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\Translations;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Service\EventDispatcher;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Render\Command\SiteExportCommand;
use YesWiki\Render\SiteExport\ExportFolder;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** `site:export` writes what an anonymous visitor reads, and nothing else. */
#[RequiresPhp('>= 8.4.0')]
class SiteExportTest extends YesWikiTestCase
{
    private const PUBLIC_TAG = 'SiteExportPublic';
    private const PRIVATE_TAG = 'SiteExportPrivate';
    private const STAMP = '20260101000000_20260101000000';
    private const SECRET = 'the-secret-of-the-private-page';

    private const FIELD_SECRET = 'the-secret-field-of-an-entry';

    private string $folder;
    private string $publicFile;
    private string $privateFile;
    private ?string $formId = null;

    /** @var list<string> */
    private array $tags = [];

    /** @var list<string> */
    private array $entries = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir() . '/yeswiki-site-export-' . bin2hex(random_bytes(4)) . '/site';
        mkdir(dirname($this->folder));
        $this->publicFile = 'files/' . self::PUBLIC_TAG . '_logo_' . self::STAMP . '.png';
        $this->privateFile = 'files/' . self::PRIVATE_TAG . '_orgchart_' . self::STAMP . '.png';
        $storage = $this->getWiki()->services->get(Storage::class);
        $storage->write($this->publicFile, 'public picture');
        $storage->write($this->privateFile, self::SECRET);
        $this->write(self::PRIVATE_TAG, self::SECRET, '@admins');
        $this->write(self::PUBLIC_TAG, implode("\n\n", [
            'Hello from the public page.',
            "<img src=\"{$this->publicFile}\"> <img src=\"{$this->privateFile}\">",
            "[the chart]({$this->privateFile})",
            '[home](' . $this->homeTag() . ') [nowhere](SiteExportNowhere)',
        ]), '*');
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        $services->get(Storage::class)->delete($this->publicFile);
        $services->get(Storage::class)->delete($this->privateFile);
        foreach ($this->tags as $tag) {
            $services->get(AclService::class)->delete($tag);
            $services->get(PageManager::class)->deleteOrphaned($tag);
        }
        foreach ($this->entries as $tag) {
            $services->get(EntryManager::class)->delete($tag, true);
            $services->get(AclService::class)->delete($tag);
        }
        if ($this->formId !== null) {
            $services->get(FormManager::class)->delete($this->formId);
        }
        $this->removeFolder(dirname($this->folder));
        parent::tearDown();
    }

    private function removeFolder(string $folder): void
    {
        $inside = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($inside as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($folder);
    }

    /** @param array<string, mixed> $more what its body holds besides its content */
    private function write(string $tag, string $content, string $readers = '*', array $more = []): void
    {
        $this->tags[] = $tag;
        $this->getWiki()->services->get(PageManager::class)->save($tag, [PageBody::CONTENT => $content] + $more, '', true);
        $this->getWiki()->services->get(AclService::class)->save($tag, 'read', $readers);
    }

    /** A form whose last two fields only administrators read. */
    private function createForm(): string
    {
        $forms = $this->getWiki()->services->get(FormManager::class);
        $this->formId = (string)$forms->findNewId();
        $forms->create([
            'id' => $this->formId,
            'label' => 'SiteExportTest form',
            'template' => json_encode([
                ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre', 'required' => '1'],
                ['type' => 'texte', 'name' => 'bf_ville', 'label' => 'Ville'],
                ['type' => 'texte', 'name' => 'bf_note', 'label' => 'Note', 'read_access' => '@admins'],
                ['type' => 'champs_mail', 'name' => 'bf_mail', 'label' => 'Email', 'read_access' => '@admins'],
            ]),
            'condition' => '',
        ]);

        return $this->formId;
    }

    private function createEntry(string $tag, string $town, string $readers = '*'): void
    {
        $services = $this->getWiki()->services;
        $services->get(EntryManager::class)->create((string)$this->formId, [
            'antispam' => 1,
            'tag' => $tag,
            'bf_titre' => "Title of $tag",
            'bf_ville' => $town,
            'bf_note' => self::FIELD_SECRET,
            'bf_mail' => self::FIELD_SECRET . '@example.org',
        ]);
        $this->entries[] = $tag;
        $services->get(AclService::class)->save($tag, 'read', $readers);
    }

    private function homeTag(): string
    {
        return (string)$this->getWiki()->services->get(RuntimeConfig::class)['root_page'];
    }

    /** @param array<string, string> $options */
    private function export(array $options = []): CommandTester
    {
        $tester = new CommandTester(new SiteExportCommand($this->getWiki()->services));
        $tester->execute(['folder' => $this->folder] + $options);

        return $tester;
    }

    /** @return array<string, string> path in the export => contents */
    private function exported(): array
    {
        $files = [];
        $found = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($found as $file) {
            $files[substr($file->getPathname(), strlen($this->folder) + 1)] = (string)file_get_contents($file->getPathname());
        }

        return $files;
    }

    private function publicPage(): string
    {
        return $this->exported()[self::PUBLIC_TAG . '/index.html'] ?? '';
    }

    public function testAPrivatePageAndItsFileStayOutEvenWhenAnAdministratorExports(): void
    {
        $this->actAs($this->adminName());
        $tester = $this->export();
        $signedIn = $this->getWiki()->services->get(AuthenticationService::class)->signedInName();
        $this->actAs(null);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame($this->adminName(), $signedIn);
        $exported = $this->exported();
        $this->assertArrayHasKey(self::PUBLIC_TAG . '/index.html', $exported);
        $this->assertArrayNotHasKey(self::PRIVATE_TAG . '/index.html', $exported);
        $this->assertSame('public picture', $exported[$this->publicFile] ?? null);
        $this->assertArrayNotHasKey($this->privateFile, $exported);
        foreach ($exported as $path => $contents) {
            $this->assertStringNotContainsString(self::SECRET, $contents, $path);
            $this->assertStringStartsNotWith('private/', $path);
            $this->assertDoesNotMatchRegularExpression('/\.(php|env|ya?ml)$/', $path);
        }
    }

    public function testAPageStandsWithoutTheWiki(): void
    {
        $this->export(['--url' => 'https://www.example.org']);
        $page = $this->publicPage();

        $this->assertStringContainsString('Hello from the public page.', $page);
        $this->assertStringContainsString('src="/' . $this->publicFile . '"', $page);
        $this->assertStringContainsString('<a href="/"', $page);
        $this->assertStringContainsString('<link rel="canonical" href="https://www.example.org/' . self::PUBLIC_TAG . '/">', $page);
        $this->assertStringNotContainsString(basename($this->privateFile), $page);
        $this->assertStringContainsString('the chart', $page);
        $this->assertDoesNotMatchRegularExpression('~<a[^>]*SiteExportNowhere~', $page);
        $this->assertStringContainsString('"staticSite":true', $page);
        foreach (['/edit"', '/deletepage', 'yw-editbar', 'data-yw-edit', 'hx-', '<form', 'csrf-token'] as $tool) {
            $this->assertStringNotContainsString($tool, $page, $tool);
        }

        $exported = $this->exported();
        $this->assertStringContainsString('window.location.replace', $exported['index.html']);
        $this->assertArrayHasKey('404.html', $exported);
        $this->assertStringContainsString('<loc>https://www.example.org/' . self::PUBLIC_TAG . '/</loc>', $exported['sitemap.xml']);
        $this->assertStringNotContainsString(self::PRIVATE_TAG, $exported['sitemap.xml']);
    }

    public function testASecondExportWritesNothingThatDidNotChange(): void
    {
        $this->export();
        $this->assertStringContainsString(' 0 written, 0 removed', $this->export()->getDisplay());
    }

    public function testAPageThatBecamePrivateLeavesTheExportWithItsFile(): void
    {
        $this->export();
        file_put_contents($this->folder . '/CNAME', 'not written by the export');
        $this->getWiki()->services->get(AclService::class)->save(self::PUBLIC_TAG, 'read', '@admins');

        $tester = $this->export();

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $exported = $this->exported();
        $this->assertArrayNotHasKey(self::PUBLIC_TAG . '/index.html', $exported);
        $this->assertArrayNotHasKey($this->publicFile, $exported);
        $this->assertDirectoryDoesNotExist($this->folder . '/' . self::PUBLIC_TAG);
        $this->assertArrayHasKey('CNAME', $exported);
        $this->assertArrayHasKey('index.html', $exported);
    }

    public function testARedirectIsFollowedHoweverManyTimesItIsVisited(): void
    {
        $this->write(self::PUBLIC_TAG, '{{redirect page="' . $this->homeTag() . '"}}', '*');
        $runtime = $this->getWiki()->services->get(YesWikiRuntime::class);

        $statuses = array_map(static fn (): int => $runtime->visit(self::PUBLIC_TAG)->getStatusCode(), range(1, 4));
        $this->export();

        $this->assertSame([302, 302, 302, 302], $statuses);
        $this->assertStringContainsString('content="0; url=/"', $this->publicPage());
    }

    public function testAFolderHoldingSomethingElseIsRefused(): void
    {
        mkdir($this->folder);
        file_put_contents($this->folder . '/thesis.txt', 'years of work');

        $tester = $this->export();

        $this->assertNotSame(0, $tester->getStatusCode());
        $this->assertSame(['thesis.txt' => 'years of work'], $this->exported());
    }

    public function testAManifestCannotNameAFileOutsideTheFolder(): void
    {
        mkdir($this->folder);
        $outside = dirname($this->folder) . '/outside.txt';
        file_put_contents($outside, 'elsewhere');
        file_put_contents($this->folder . '/' . ExportFolder::MANIFEST, '{"files": ["../outside.txt"], "pages": {}}');

        $this->assertNotSame(0, $this->export()->getStatusCode());
        $this->assertFileExists($outside);
    }

    public function testAPageThatDoesNotRenderIsNamedAndKeepsItsLastVersion(): void
    {
        $this->export();
        $before = $this->publicPage();
        $services = $this->getWiki()->services;
        $dispatcher = $services->get(EventDispatcher::class);
        $breaks = static function (RequestEvent $event): void {
            if ($event->getRequest()->attributes->get('_tag') === self::PUBLIC_TAG) {
                $event->setResponse(new Response('broken', 500));
            }
        };
        $dispatcher->addListener('kernel.request', $breaks, 1000);
        try {
            $tester = $this->export();
        } finally {
            $dispatcher->removeListener('kernel.request', $breaks);
        }

        $this->assertNotSame(0, $tester->getStatusCode());
        $this->assertStringContainsString(self::PUBLIC_TAG, $tester->getDisplay());
        $this->assertSame($before, $this->publicPage());
        $this->assertArrayHasKey($this->publicFile, $this->exported());
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function addresses(): iterable
    {
        yield 'with a public address' => [['--url' => 'https://www.example.org/site']];
        yield 'without one' => [[]];
    }

    /** @param array<string, string> $options */
    #[DataProvider('addresses')]
    public function testNothingLeadsBackToTheWiki(array $options): void
    {
        $base = rtrim((string)preg_replace('~(index\.php)?\?.*$~', '', (string)$this->getWiki()->services->get(RuntimeConfig::class)['base_url']), '/');
        $this->createForm();
        $this->write('SiteExportFormOnly', '{{bazar id="' . $this->formId . '" view="saisir" showmenu="0"}}');
        $this->write(self::PUBLIC_TAG, implode("\n\n", [
            'Hello. {{login}}',
            "Read [the private page]($base/?" . self::PRIVATE_TAG . ') in this sentence.',
            '[add an entry](SiteExportFormOnly)',
            '[as a PDF](' . self::PUBLIC_TAG . '/pdf)',
            "The home page is at $base/?" . $this->homeTag() . ' as everybody knows.',
            "Ask $base/?api/forms for more.",
        ]));

        $tester = $this->export($options);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $exported = $this->exported();
        $page = $exported[self::PUBLIC_TAG . '/index.html'];
        $this->assertArrayNotHasKey('SiteExportFormOnly/index.html', $exported);
        $this->assertStringContainsString('SiteExportFormOnly', $tester->getDisplay());
        $this->assertStringContainsString("$base/?api/forms", $tester->getDisplay());
        $this->assertStringContainsString('Read the private page in this sentence.', $page);
        $site = $options['--url'] ?? '';
        $this->assertMatchesRegularExpression('~The home page is at <a href="' . parse_url($site, PHP_URL_PATH) . '/">' . preg_quote($site, '~') . '/</a> as everybody knows\.~', $page);
        foreach (['<form', '/pdf', 'account-link', 'SiteExportFormOnly', self::PRIVATE_TAG] as $gone) {
            $this->assertStringNotContainsString($gone, $page, $gone);
        }
        $this->assertSame(1, substr_count($page, $base));
        $this->assertSame($options !== [], isset($exported['feed.xml'], $exported['sitemap.xml']));
        $this->assertSame($options === [], str_contains($tester->getDisplay(), 'no --url'));
        foreach ($exported as $path => $contents) {
            $this->assertStringNotContainsString('exported-site.invalid', $contents, $path);
            if (preg_match('/\.(json|xml|js|css)$/', $path) === 1) {
                $this->assertStringNotContainsString($base . '/', $contents, $path);
                $this->assertStringNotContainsString(str_replace('/', '\/', $base . '/'), $contents, $path);
            }
        }
    }

    public function testEveryLanguageOfferedHasItsOwnPages(): void
    {
        $this->translatingInto('en');
        $config = $this->getWiki()->services->get(RuntimeConfig::class);
        $defaultWas = $config['default_language'] ?? null;
        $config['default_language'] = 'fr';
        $this->write(self::PUBLIC_TAG, 'Bonjour à tous. [accueil](' . $this->homeTag() . ')', '*', [
            Translations::BODY_KEY => ['en' => [PageBody::CONTENT => 'Hello everybody. [home](' . $this->homeTag() . ')']],
        ]);

        $tester = $this->export(['--url' => 'https://www.example.org']);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $exported = $this->exported();
        $french = $exported[self::PUBLIC_TAG . '/index.html'];
        $english = $exported['en/' . self::PUBLIC_TAG . '/index.html'];
        $this->assertStringContainsString('Bonjour à tous.', $french);
        $this->assertStringContainsString('Hello everybody.', $english);
        $this->assertStringNotContainsString('Bonjour', $english);
        $this->assertStringContainsString('<html lang="fr"', $french);
        $this->assertStringContainsString('<html lang="en"', $english);
        $this->assertStringContainsString('href="/en/"', $english);
        foreach ([$french, $english] as $page) {
            $this->assertStringContainsString('hreflang="en" href="https://www.example.org/en/' . self::PUBLIC_TAG . '/"', $page);
            $this->assertStringContainsString('hreflang="x-default" href="https://www.example.org/' . self::PUBLIC_TAG . '/"', $page);
            $this->assertMatchesRegularExpression('~<a class="yw-switcher__option[^>]*href="/en/' . self::PUBLIC_TAG . '/"~', $page);
        }
        foreach (['en/index.html', 'en/404.html'] as $path) {
            $this->assertMatchesRegularExpression('~<a class="yw-switcher__option[^>]*href="/" hreflang="fr"~', $exported[$path]);
        }
        foreach (['en/index.html', 'en/404.html', 'en/feed.xml'] as $path) {
            $this->assertArrayHasKey($path, $exported);
        }
        $this->assertArrayNotHasKey('es/index.html', $exported);
        $this->assertStringContainsString('["/en/"].forEach', $exported['404.html']);
        $this->assertStringContainsString('<language>en</language>', $exported['en/feed.xml']);
        $this->assertStringContainsString('<loc>https://www.example.org/en/' . self::PUBLIC_TAG . '/</loc>', $exported['sitemap.xml']);

        $again = $this->export(['--url' => 'https://www.example.org'])->getDisplay();
        $config['default_language'] = $defaultWas ?? 'fr';

        $this->assertStringContainsString(' 0 written, 0 removed', $again);
    }

    public function testAKeywordHasAPageWhileAPublicContentCarriesIt(): void
    {
        $keywords = static fn (string ...$words): array => [PageBody::KEYWORDS => $words];
        $this->write(self::PUBLIC_TAG, '{{tagcloud}}', '*', $keywords('Économie circulaire', 'Z question', 'z-question'));
        $this->write(self::PRIVATE_TAG, self::SECRET, '@admins', $keywords('Z question', 'Zsecretword'));
        self::reindexWaitingContents($this->getWiki());

        $tester = $this->export();

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $exported = $this->exported();
        $this->assertStringContainsString('href="/' . self::PUBLIC_TAG . '/"', $exported['keywords/economie-circulaire/index.html']);
        $this->assertStringContainsString('href="/keywords/economie-circulaire/"', $this->publicPage());
        $this->assertStringNotContainsString('data-content=', $this->publicPage());
        $this->assertCount(2, preg_grep('~^keywords/z-question(-[0-9a-f]+)?/index\.html$~', array_keys($exported)) ?: []);
        foreach ($exported as $path => $contents) {
            $this->assertStringNotContainsStringIgnoringCase('zsecretword', $path . $contents, $path);
        }

        $this->write(self::PUBLIC_TAG, 'No keyword left.');
        self::reindexWaitingContents($this->getWiki());
        $this->export();

        $this->assertSame([], preg_grep('~^keywords/(economie|z-question)~', array_keys($this->exported())));
    }

    public function testFeedsOnlyHoldWhatIsPublic(): void
    {
        $this->createForm();
        $this->createEntry('SiteExportEntryOne', 'Nantes');
        $this->createEntry('SiteExportEntryHidden', 'Hiddenville', '@admins');
        $feed = 'feeds/form-' . $this->formId . '.xml';

        $this->export(['--url' => 'https://www.example.org']);
        $exported = $this->exported();

        $xml = new \DOMDocument();
        $this->assertTrue($xml->loadXML($exported[$feed]));
        $this->assertSame(['https://www.example.org/SiteExportEntryOne/'], array_map(
            static fn (\DOMElement $item): string => (string)$item->getElementsByTagName('link')->item(0)?->textContent,
            iterator_to_array($xml->getElementsByTagName('item'), false)
        ));
        $this->assertStringContainsString('Nantes', $exported[$feed]);
        $this->assertStringContainsString('href="/' . $feed . '"', $exported['index.html']);
        $this->assertStringContainsString('SiteExportEntryOne', $exported['feed.xml']);
        foreach (preg_grep('/\.xml$/', array_keys($exported)) ?: [] as $path) {
            foreach ([self::FIELD_SECRET, 'Hiddenville', 'SiteExportEntryHidden', 'creator', 'author'] as $secret) {
                $this->assertStringNotContainsString($secret, $exported[$path], $path);
            }
        }

        $this->getWiki()->services->get(AclService::class)->save('SiteExportEntryOne', 'read', '@admins');
        $this->export(['--url' => 'https://www.example.org']);

        $this->assertArrayNotHasKey($feed, $this->exported());
    }

    public function testAListCarriesWhatTheBrowserFiltersItWith(): void
    {
        $this->createForm();
        $this->createEntry('SiteExportEntryOne', 'Nantes');
        $this->createEntry('SiteExportEntryTwo', 'Angers');
        $this->createEntry('SiteExportEntryHidden', 'Hiddenville', '@admins');
        $this->write(self::PUBLIC_TAG, '{{entrylist id="' . $this->formId . '" template="list" entrydisplay="accordion" search="1" searchfields="bf_ville,bf_note,bf_mail"'
            . ' groups="bf_ville,bf_note,owner" pagination="1" sortfields="bf_ville"}}');

        $tester = $this->export();

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $page = $this->publicPage();
        $this->assertSame(1, preg_match('~<script type="application/json" class="yw-entry-list__index">(.*?)</script>~s', $page, $found));
        $index = json_decode($found[1] ?? '', true);
        $this->assertSame(1, $index['perPage']);
        $entries = array_column($index['entries'], null, 'tag');
        $this->assertEqualsCanonicalizing(['SiteExportEntryOne', 'SiteExportEntryTwo'], array_keys($entries));
        $this->assertSame(['bf_ville' => ['Nantes']], $entries['SiteExportEntryOne']['facets']);
        $this->assertStringContainsString('Nantes', $entries['SiteExportEntryOne']['text']);
        $this->assertSame(1, substr_count($page, 'data-yw-list-entry="SiteExportEntryOne"'));
        $this->assertSame(1, substr_count($page, 'data-yw-list-entry="SiteExportEntryTwo"'));
        $this->assertStringContainsString('hx-get="/fragments/SiteExportEntryOne.html"', $page);
        $exported = $this->exported();
        $this->assertStringContainsString('Nantes', $exported['fragments/SiteExportEntryOne.html']);
        $this->assertStringContainsString('entry-list-browser.js', $page);
        $this->assertStringNotContainsString('data-owner', $page);
        foreach ($exported as $path => $contents) {
            $this->assertStringNotContainsString(self::FIELD_SECRET, $contents, $path);
            $this->assertStringNotContainsString('Hiddenville', $contents, $path);
        }
    }
}
