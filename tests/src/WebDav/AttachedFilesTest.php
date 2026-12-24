<?php

namespace YesWiki\Test\WebDav;

use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\Trash;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Test\Core\YesWikiTestCase;
use YesWiki\WebDav\Entity\FilesFolder;
use YesWiki\WebDav\Entity\StoredFile;
use YesWiki\WebDav\Service\AttachedFiles;
use YesWiki\WebDav\Service\ContentFiles;
use YesWiki\WebDav\Service\FileNames;

require_once 'tests/YesWikiTestCase.php';

/** Pictures and documents exchanged with the wiki as files. */
class AttachedFilesTest extends YesWikiTestCase
{
    private const WRITER = 'AttachedFilesWriter';
    private const OTHER = 'AttachedFilesOther';

    private AttachedFiles $files;
    private ContentFiles $contents;
    private FilesFolder $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $services = $this->getWiki()->services;
        foreach ([self::WRITER, self::OTHER] as $name) {
            $services->get(UserManager::class)->getOneByName($name)
                ?: $services->get(UserManager::class)->create($name, strtolower($name) . '@example.org', bin2hex(random_bytes(8)));
        }
        $this->files = $services->get(AttachedFiles::class);
        $this->contents = $services->get(ContentFiles::class);
        $this->folder = new FilesFolder($this->files, $this->contents);
        self::actAs(self::WRITER);
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        self::actAs(self::adminName());
        $db = $services->get(DbService::class);
        foreach (array_unique(array_column($db->loadAll("SELECT tag FROM {$db->prefixTable('pages')} WHERE LOWER(tag) LIKE ?", ['%joindav%']), 'tag')) as $tag) {
            $services->get(Trash::class)->restore($tag);
            $services->get(FileManager::class)->delete($tag);
            $services->get(PageManager::class)->deleteOrphaned($tag);
            $services->get(AclService::class)->delete($tag);
            $services->get(TripleStore::class)->delete($tag, FileNames::PROPERTY, null, '', '');
        }
        $services->get(FileNames::class)->startNewRequest();
        foreach ([self::WRITER, self::OTHER] as $name) {
            $user = $services->get(UserManager::class)->getOneByName($name);
            if ($user !== null) {
                $services->get(UserManager::class)->delete($user);
            }
        }
        self::actAs(null);
        parent::tearDown();
    }

    /** @param int<1, max> $width */
    private static function png(int $width = 1): string
    {
        ob_start();
        imagepng(imagecreatetruecolor($width, 1) ?: throw new \RuntimeException('no image'));

        return (string)ob_get_clean();
    }

    private function sent(string $name): StoredFile
    {
        return $this->folder->getChild($name);
    }

    private function urlOf(string $name): string
    {
        return $this->getWiki()->services->get(UrlFormatter::class)->href('', "api/files/{$this->sent($name)->tag}/download", [], false);
    }

    private function content(string $tag): string
    {
        return (string)($this->getWiki()->services->get(PageManager::class)->getOne($tag, null, false, true)['body']['content'] ?? '');
    }

    /** @return list<string> */
    private function listed(): array
    {
        return array_map(static fn (StoredFile $file): string => $file->getName(), $this->folder->getChildren());
    }

    public function testAPictureComesBackUnderItsNameAndByteForByte(): void
    {
        $this->folder->createFile('Capture joindav 1.png', self::png());
        $file = $this->sent('Capture joindav 1.png');

        $this->assertSame(self::png(), stream_get_contents($file->get()));
        $this->assertSame([strlen(self::png()), 'image/png'], [$file->getSize(), $file->getContentType()]);
        $this->assertSame(['sha1' => sha1(self::png()), 'md5' => md5(self::png())], $file->checksums());
        $this->assertContains('Capture joindav 1.png', $this->listed());
    }

    public function testTwoFilesThatDifferByTheirExtensionStayApart(): void
    {
        $this->folder->createFile('deux joindav.png', self::png());
        $this->folder->createFile('deux joindav.txt', 'texte');

        $this->assertSame('texte', stream_get_contents($this->sent('deux joindav.txt')->get()));
        $this->assertNotSame($this->sent('deux joindav.png')->tag, $this->sent('deux joindav.txt')->tag);
    }

    /** @return array<string, array{string, string}> */
    public static function writtenPictures(): array
    {
        return [
            'Obsidian' => ['![[Vue joindav.png|300]]', '![Vue joindav.png](URL)'],
            'Obsidian, with a text' => ['![[Vue joindav.png|La vue]]', '![La vue](URL)'],
            'Markdown' => ['![vue](../files/Vue%20joindav.png)', '![vue](URL)'],
            'Markdown, between angle brackets' => ['![vue](<../files/Vue joindav.png>)', '![vue](URL)'],
            'a link' => ['[[Vue joindav.png|voir]]', '[voir](URL)'],
            'code' => ['`![[Vue joindav.png]]`', '`![[Vue joindav.png]]`'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('writtenPictures')]
    public function testAPageShowsAPictureHoweverItsEditorWritesIt(string $written, string $stored): void
    {
        $this->folder->createFile('Vue joindav.png', self::png());
        $this->contents->create('pages', 'PageJoindav.md', "Avant {$written} après");

        $this->assertSame('Avant ' . str_replace('URL', $this->urlOf('Vue joindav.png'), $stored) . ' après', $this->content('PageJoindav'));
        $this->assertSame("Avant {$written} après", $this->contents->find('pages', 'PageJoindav.md')?->get());
    }

    public function testAnotherPersonReadsARelativeLink(): void
    {
        $this->folder->createFile('Vue joindav.png', self::png());
        $this->contents->create('pages', 'PageJoindav.md', '![[Vue joindav.png]]');
        self::actAs(self::OTHER);

        $this->assertSame('![Vue joindav.png](../files/Vue%20joindav.png)', $this->contents->find('pages', 'PageJoindav.md')?->get());
    }

    public function testAPageSentBeforeItsPictureShowsItOnceItArrives(): void
    {
        $sent = "![[Tard joindav.png]]\n[le plan](../files/plan%20joindav.pdf)";
        $this->contents->create('pages', 'PageJoindav.md', $sent);
        $this->assertSame($sent, $this->content('PageJoindav'));

        $this->folder->createFile('Tard joindav.png', self::png());
        $this->assertSame("![Tard joindav.png]({$this->urlOf('Tard joindav.png')})\n[le plan](../files/plan%20joindav.pdf)", $this->content('PageJoindav'));
        $this->assertSame($sent, $this->contents->find('pages', 'PageJoindav.md')?->get());
    }

    public function testAFileTakesTheReadersOfThePageThatShowsIt(): void
    {
        $this->folder->createFile('prive joindav.png', self::png());
        self::actAs(self::OTHER);
        $this->assertNull($this->files->find('prive joindav.png'));
        $this->assertNotContains('prive joindav.png', $this->listed());

        self::actAs(self::WRITER);
        $this->contents->create('pages', 'SecretJoindav.md', 'x');
        $this->getWiki()->services->get(AclService::class)->save('SecretJoindav', 'read', self::WRITER);
        $this->contents->find('pages', 'SecretJoindav.md')?->put('![[prive joindav.png]]');
        self::actAs(self::OTHER);
        $this->assertNull($this->files->find('prive joindav.png'));

        self::actAs(self::WRITER);
        $this->folder->createFile('public joindav.png', self::png());
        $this->contents->create('pages', 'PageJoindav.md', '![[public joindav.png]]');
        self::actAs(self::OTHER);
        $this->assertNotNull($this->files->find('public joindav.png'));
    }

    public function testOnlyItsOwnerChangesAFileAndItKeepsItsAddress(): void
    {
        $etag = $this->folder->createFile('retouche joindav.png', self::png());
        $this->contents->create('pages', 'PageJoindav.md', '![[retouche joindav.png]]');
        $before = $this->sent('retouche joindav.png');
        $this->assertSame($etag, $before->getETag());
        self::actAs(self::OTHER);
        try {
            $this->sent('retouche joindav.png')->put(self::png(2));
            $this->fail('somebody else changed the picture');
        } catch (Forbidden) {
            $this->assertSame(self::png(), stream_get_contents($this->sent('retouche joindav.png')->get()));
        }

        self::actAs(self::WRITER);
        $this->sent('retouche joindav.png')->put(self::png(2));
        $after = $this->sent('retouche joindav.png');
        $this->assertSame([$before->tag, self::png(2)], [$after->tag, stream_get_contents($after->get())]);
        $this->assertNotSame($before->getETag(), $after->getETag());
        $this->assertSame($after->getETag(), $after->put(self::png(2)));
    }

    public function testARenamedFileKeepsItsAddressAndItsType(): void
    {
        $this->folder->createFile('avant joindav.png', self::png());
        $this->folder->createFile('pris joindav.png', self::png());
        $tag = $this->sent('avant joindav.png')->tag;
        $this->sent('avant joindav.png')->setName('Après joindav.png');
        $this->assertSame($tag, $this->sent('Après joindav.png')->tag);

        try {
            $this->sent('Après joindav.png')->setName('pris joindav.png');
            $this->fail('two files have the same name');
        } catch (Conflict) {
        }
        $this->expectException(Forbidden::class);
        $this->sent('Après joindav.png')->setName('Après joindav.svg');
    }

    public function testADeletedFileComesBackWithItsAddressAndLeavesTheDiskWhenErased(): void
    {
        $services = $this->getWiki()->services;
        $this->folder->createFile('corbeille joindav.png', self::png());
        $tag = $this->sent('corbeille joindav.png')->tag;
        $path = (string)$services->get(FileManager::class)->getPhysicalPath($tag);
        $this->sent('corbeille joindav.png')->delete();
        $this->assertFalse($this->folder->childExists('corbeille joindav.png'));

        $this->folder->createFile('corbeille joindav.png', self::png(2));
        $this->assertSame($tag, $this->sent('corbeille joindav.png')->tag);
        $this->assertSame(self::png(2), stream_get_contents($this->sent('corbeille joindav.png')->get()));

        $this->sent('corbeille joindav.png')->delete();
        $services->get(Trash::class)->erase($tag);
        $this->assertFalse($services->get(Storage::class)->fileExists($path));
    }

    /** @return array<string, array{string, string, class-string<\Throwable>}> */
    public static function refused(): array
    {
        return [
            'a page' => ['note joindav.md', 'x', Forbidden::class],
            'a hidden file' => ['.joindav.png', 'x', Forbidden::class],
            'a program' => ['joindav.php', '<?php', BadRequest::class],
            'a program in disguise' => ['joindav.php.png', '<?php', BadRequest::class],
        ];
    }

    /** @param class-string<\Throwable> $refusal */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testWhatIsNoAttachedFileIsRefused(string $name, string $bytes, string $refusal): void
    {
        $this->expectException($refusal);
        $this->folder->createFile($name, $bytes);
    }

    public function testASvgLosesItsScripts(): void
    {
        $this->folder->createFile('dessin joindav.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="1" height="1"/></svg>');
        $file = $this->sent('dessin joindav.svg');
        $bytes = (string)stream_get_contents($file->get());

        $this->assertStringNotContainsString('script', $bytes);
        $this->assertSame(strlen($bytes), $file->getSize());
    }
}
