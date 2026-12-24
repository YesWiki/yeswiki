<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\EntryUploads;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** What entries uploaded in files/ becomes File Content that follows the entry's rights. */
class EntryUploadsTest extends YesWikiTestCase
{
    private const FORM = '999943';

    private const FOLDER = 'files/entry-uploads-test';

    private string $owner = '';

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->service(AuthenticationService::class)->connectFirstAdmin();
        if ($admin === null) {
            $this->markTestSkipped('no admin account in the test wiki');
        }
        $this->owner = $this->service(AuthenticationService::class)->getLoggedUserName();
        $this->service(FormManager::class)->create(['id' => self::FORM, 'label' => 'Entry uploads test', 'condition' => '', 'template' => json_encode([
            ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre'],
            ['type' => 'image', 'name' => 'bf_image', 'label' => 'Image'],
            ['type' => 'fichier', 'name' => 'bf_doc', 'label' => 'Document'],
            ['type' => 'fichier', 'name' => 'bf_secret', 'label' => 'Secret', 'read_access' => '@admins'],
        ])]);
        $this->service(Storage::class)->makeDirectory(self::FOLDER);
    }

    protected function tearDown(): void
    {
        foreach ($this->service(FileManager::class)->getAllFileTags() as $tag) {
            if (str_starts_with((string)($this->service(FileManager::class)->getOne($tag)['uploaded_from'] ?? ''), 'EntryUploadsTest')) {
                $this->service(FileManager::class)->delete($tag);
            }
        }
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->service(PageManager::class)->deleteOrphaned('EntryUploadsTest' . $name);
        }
        $this->service(FormManager::class)->delete(self::FORM);
        $this->service(Storage::class)->deleteDirectory(self::FOLDER);
        $this->service(AuthenticationService::class)->logout();
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'from a field' => ['Fiche_imagebf_image_photo.jpg', 'photo.jpg'],
            'with its dates' => ['Fiche_imagebf_image_photo_20200101000000_20200102000000.jpg', 'photo.jpg'],
            'a document' => ['Fiche_fichierbf_doc_mon_rapport_20200101000000_20200102000000.pdf_', 'mon_rapport.pdf'],
            'without the field' => ['Fiche_photo.png', 'photo.png'],
            'as it was' => ['photo.png', 'photo.png'],
            'downloaded' => [str_repeat('a1', 20) . '_photo.png', 'photo.png'],
            'nothing left' => ['Fiche_.png', 'Fiche_.png'],
        ];
    }

    #[DataProvider('names')]
    public function testTheFileGetsItsOwnNameBack(string $stored, string $expected): void
    {
        $property = str_contains($stored, 'fichier') ? 'fichierbf_doc' : 'imagebf_image';
        $this->assertSame($expected, EntryUploads::originalName($stored, 'Fiche', $property));
    }

    public function testAnUploadBecomesAFileWithItsEntrysOwnerAndReaders(): void
    {
        $this->entry('One', ['imagebf_image' => 'EntryUploadsTestOne_imagebf_image_photo.png', 'fichierbf_doc' => 'EntryUploadsTestOne_fichierbf_doc_essai.txt'], '@admins');
        $db = $this->service(DbService::class);
        $this->service(PageManager::class)->save('EntryUploadsTestOne', ['bf_titre' => 'Autre'] + $this->body('One'), '', true);

        $report = $this->move(['One']);

        $this->assertSame([2, ['EntryUploadsTestOne'], [], [], [], []], array_values($report));
        $file = $this->fileOf('One', 'imagebf_image');
        $this->assertSame('photo.webp', $file['original_filename']);
        $this->assertSame('image/webp', $file['mime_type']);
        $this->assertSame(IMAGETYPE_WEBP, $this->service(Storage::class)->imageSize((string)$this->service(FileManager::class)->getPhysicalPath($file['tag']))[2] ?? null);
        $this->assertSame('@admins', $this->service(AclService::class)->load($file['tag'], 'read')['list'] ?? null);
        $this->assertSame($this->owner, $this->service(PageManager::class)->getOne($file['tag'], null, false, true)['owner'] ?? null);
        $this->assertSame('bytes of EntryUploadsTestOne_fichierbf_doc_essai.txt', $this->service(Storage::class)->read((string)$this->service(FileManager::class)->getPhysicalPath($this->fileOf('One', 'fichierbf_doc')['tag'])));
        $this->assertSame([], $this->service(Storage::class)->files(self::FOLDER), 'a public copy would escape the entry\'s rights');
        $revisions = $db->loadAll("SELECT body FROM {$db->prefixTable('pages')} WHERE tag = ?", ['EntryUploadsTestOne']);
        $this->assertCount(2, $revisions);
        foreach ($revisions as $revision) {
            $this->assertStringContainsString('api/files/', PageBody::decode((string)$revision['body'])['imagebf_image']);
        }
        $this->assertSame([0, [], [], [], [], []], array_values($this->move(['One'])), 'a second run finds nothing to do');
    }

    public function testWhatCannotBecomeAFileIsLeftAsItIs(): void
    {
        $values = ['imagebf_image' => 'EntryUploadsTestOne_imagebf_image_lost.png', 'fichierbf_secret' => 'EntryUploadsTestOne_fichierbf_secret_a.txt', 'fichierbf_doc' => 'https://example.org/a.pdf'];
        $this->entry('One', $values);
        $this->service(Storage::class)->delete(self::FOLDER . '/' . $values['imagebf_image']);

        $report = $this->move(['One']);

        $this->assertSame([0, []], [$report['files'], $report['entries']]);
        $this->assertCount(1, $report['missing']);
        $this->assertCount(1, $report['restricted']);
        $this->assertEquals($values, array_intersect_key($this->body('One'), $values));
    }

    public function testEntriesShareAFileOnlyWhenTheyShareTheirReaders(): void
    {
        foreach (['One' => '*', 'Two' => '*', 'Three' => '@admins'] as $name => $readers) {
            $this->entry($name, ['imagebf_image' => 'shared.png'], $readers);
        }

        $this->assertSame(2, $this->move(['One', 'Two', 'Three'])['files']);
        $this->assertSame([], $this->service(Storage::class)->files(self::FOLDER));

        $this->assertSame($this->fileOf('One', 'imagebf_image')['tag'], $this->fileOf('Two', 'imagebf_image')['tag']);
        $this->assertNotSame($this->fileOf('One', 'imagebf_image')['tag'], $this->fileOf('Three', 'imagebf_image')['tag']);
    }

    public function testAnUploadSomethingElseNamesAlsoStaysInItsFolder(): void
    {
        $this->entry('One', ['imagebf_image' => 'named-by-a-page.png']);
        $this->service(PageManager::class)->save('EntryUploadsTestTwo', ['content' => '![x](files/named-by-a-page.png)'], '', true, null, PageType::PAGE);

        $this->assertSame([self::FOLDER . '/named-by-a-page.png'], $this->move(['One'])['kept']);
        $this->assertTrue($this->service(Storage::class)->fileExists(self::FOLDER . '/named-by-a-page.png'));
    }

    public function testAnImportOnlyDeletesWhatItDownloaded(): void
    {
        $downloaded = sha1('https://example.org/a.png') . '_a.png';
        $this->entry('One', ['imagebf_image' => $downloaded]);
        $this->entry('Two', ['imagebf_image' => 'put-there-by-hand.png']);

        $this->assertSame([self::FOLDER . '/put-there-by-hand.png'], $this->move(['One', 'Two'], true)['kept']);

        $this->assertSame([self::FOLDER . '/put-there-by-hand.png'], $this->service(Storage::class)->files(self::FOLDER));
        $this->assertSame('a.webp', $this->fileOf('One', 'imagebf_image')['original_filename']);
        $this->assertSame($downloaded, $this->service(EntryUploads::class)->formerName((string)$this->body('One')['imagebf_image']));
        $this->assertSame($downloaded, $this->service(EntryUploads::class)->formerNameStarting(sha1('https://example.org/a.png')));
    }

    /** @param array<string, string> $values */
    private function entry(string $name, array $values, string $readers = '*'): void
    {
        foreach ($values as $value) {
            if (!str_contains($value, '/')) {
                $this->service(Storage::class)->write(self::FOLDER . '/' . $value, str_ends_with($value, '.png') ? self::picture() : 'bytes of ' . $value);
            }
        }
        $tag = 'EntryUploadsTest' . $name;
        $this->service(PageManager::class)->save($tag, ['form_id' => self::FORM, 'tag' => $tag, 'bf_titre' => $name] + $values, '', true, null, PageType::ENTRY, ['read' => $readers, 'write' => '%', 'comment' => '%']);
        $this->service(EntryManager::class)->isEntry($tag);
    }

    private static function picture(): string
    {
        ob_start();
        imagepng(imagecreatetruecolor(4, 4));

        return (string)ob_get_clean();
    }

    /**
     * @param list<string> $names
     *
     * @return array{files: int, entries: list<string>, kept: list<string>, missing: list<string>, restricted: list<string>, failed: list<string>}
     */
    private function move(array $names, bool $onlyDownloads = false): array
    {
        return $this->service(EntryUploads::class)->becomeFiles(array_map(static fn (string $name): string => 'EntryUploadsTest' . $name, $names), $onlyDownloads, self::FOLDER);
    }

    /** @return array<string, mixed> */
    private function body(string $name): array
    {
        return $this->service(PageManager::class)->getOne('EntryUploadsTest' . $name, null, false, true)['body'] ?? [];
    }

    /** @return array<string, mixed> */
    private function fileOf(string $name, string $property): array
    {
        $address = (string)($this->body($name)[$property] ?? '');
        $this->assertTrue(str_starts_with($address, $this->service(UrlFormatter::class)->getBaseUrl()));
        preg_match('~api/files/([^/]+)/download$~', $address, $found);

        return $this->service(FileManager::class)->getOne(rawurldecode($found[1] ?? '')) ?? [];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        return self::getWiki()->services->get($class);
    }
}
