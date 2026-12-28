<?php

namespace YesWiki\Test\WebDav;

use PHPUnit\Framework\Attributes\DataProvider;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\INode;
use YesWiki\Content\Message\RewriteRenamedTag;
use YesWiki\Content\Message\RewriteRenamedTagHandler;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\ListManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\TagRename;
use YesWiki\Content\Service\Trash;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Test\Core\YesWikiTestCase;
use YesWiki\WebDav\Entity\ContentFile;
use YesWiki\WebDav\Entity\FilesFolder;
use YesWiki\WebDav\Entity\FormsFolder;
use YesWiki\WebDav\Entity\Vault;
use YesWiki\WebDav\Service\AttachedFiles;
use YesWiki\WebDav\Service\ContentFiles;
use YesWiki\WebDav\Service\EntryForms;
use YesWiki\WebDav\Service\FileNames;

require_once 'tests/YesWikiTestCase.php';

/** Pages and entries read and written as Markdown files. */
class ContentFilesTest extends YesWikiTestCase
{
    private const FORM_ID = '999961';
    private const WRITER = 'ContentFilesWriter';
    private const OTHER = 'ContentFilesOther';
    private const CHOICES = 'ListeContentFilesTest';

    private ContentFiles $files;
    private PageManager $pages;
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $services = $this->getWiki()->services;
        $this->files = $services->get(ContentFiles::class);
        $this->pages = $services->get(PageManager::class);
        foreach ([self::WRITER, self::OTHER] as $name) {
            $services->get(UserManager::class)->getOneByName($name)
                ?: $services->get(UserManager::class)->create($name, strtolower($name) . '@example.org', bin2hex(random_bytes(8)));
        }
        self::actAs(self::adminName());
        $services->get(ListManager::class)->create('Content files test list', [['id' => 'facile', 'label' => 'Très facile'], ['id' => 'dur', 'label' => 'Difficile']], self::CHOICES);
        $services->get(FormManager::class)->create([
            'id' => self::FORM_ID,
            'label' => 'Content files test form',
            'entry_title_template' => '{{bf_titre}}',
            'template' => implode("\n", [
                self::fieldLine('texte', 'bf_titre'),
                self::fieldLine('texte', 'bf_ville'),
                self::fieldLine('texte', 'bf_secret', '@admins', '@admins'),
                self::fieldLine('mot_de_passe', 'bf_code'),
                self::fieldLine('jour', 'bf_jour'),
                self::fieldLine('champs_mail', 'bf_mail', '', '', [6 => '0', 9 => '0']),
                self::fieldLine('lien_internet', 'bf_lien'),
                self::fieldLine('texte', 'bf_nombre', '', '', [7 => 'number']),
                self::fieldLine('texte', 'bf_court', '', '', [4 => '5']),
                self::fieldLine('liste', self::CHOICES, '', '', [6 => 'bf_niveau']),
                self::fieldLine('image', 'bf_photo'),
                self::fieldLine('fichier', 'bf_doc', '', '', [7 => '.pdf']),
                self::fieldLine('textelong', 'bf_description'),
            ]),
        ]);
        $this->files->startNewRequest();
        $this->folder = (string)($services->get(FormManager::class)->getOne(self::FORM_ID)['tag'] ?? '');
        self::actAs(self::WRITER);
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        self::actAs(self::adminName());
        $tags = [...array_column($this->pagesLike('%DavTest%'), 'tag'), ...array_keys($services->get(TagRename::class)->aliases())];
        foreach (array_unique($tags) as $tag) {
            $services->get(FileManager::class)->delete($tag);
            $this->pages->deleteOrphaned($tag);
            $services->get(AclService::class)->delete($tag);
            $services->get(TripleStore::class)->delete($tag, FileNames::PROPERTY, null, '', '');
            $services->get(TripleStore::class)->delete($tag, TagRename::ALIAS_PROPERTY, null, '', '');
        }
        $services->get(FormManager::class)->delete(self::FORM_ID);
        $services->get(ListManager::class)->delete(self::CHOICES);
        foreach ([self::WRITER, self::OTHER] as $name) {
            $user = $services->get(UserManager::class)->getOneByName($name);
            if ($user !== null) {
                $services->get(UserManager::class)->delete($user);
            }
        }
        $queue = $services->get(\YesWiki\Kernel\Service\DbService::class);
        $queue->query("DELETE FROM {$queue->prefixTable('queue')} WHERE message_type = ?", [RewriteRenamedTag::class]);
        self::actAs(null);
        parent::tearDown();
    }

    /** @param array<int, string> $more */
    private static function fieldLine(string $type, string $name, string $read = '', string $write = '', array $more = []): string
    {
        $slots = $more + array_fill(0, 16, ' ');
        ksort($slots);
        $slots[0] = $type;
        $slots[1] = $slots[2] = $name;
        $slots[11] = $read ?: ' ';
        $slots[12] = $write ?: ' ';

        return implode('***', $slots) . '***';
    }

    /** @return list<array<string, mixed>> */
    private function pagesLike(string $pattern): array
    {
        $db = $this->getWiki()->services->get(\YesWiki\Kernel\Service\DbService::class);

        return $db->loadAll("SELECT id, tag FROM {$db->prefixTable('pages')} WHERE LOWER(tag) LIKE ?", [strtolower($pattern)]);
    }

    private function file(string $folder, string $name): ContentFile
    {
        return $this->files->find($folder, $name) ?? $this->fail("{$name} is missing");
    }

    /** @return array<string, mixed> */
    private function stored(string $tag): array
    {
        return $this->pages->getOne($tag, null, false, true)['body'] ?? [];
    }

    public function testAPageKeepsTheNameNoTagCanHold(): void
    {
        $this->files->create('pages', 'Réunion du 5 DavTest.md', "Bonjour\n");

        $this->assertSame("Bonjour\n", $this->file('pages', 'Réunion du 5 DavTest.md')->get());
        $this->assertSame("Bonjour\n", $this->stored('Réunion-du-5-DavTest')['content']);
        $this->assertContains('Réunion du 5 DavTest.md', array_map(static fn (ContentFile $file): string => $file->getName(), $this->files->all('pages')));
    }

    public function testItsOwnerRenamingAPageChangesItsTagAndTheFormerOneLeadsThere(): void
    {
        $this->files->create('pages', 'AvantDavTest.md', 'x');
        $this->files->create('pages', 'LienDavTest.md', '[avant](AvantDavTest)');
        $this->file('pages', 'AvantDavTest.md')->setName('Après DavTest.md');
        $this->files->startNewRequest();

        $this->assertSame('Après-DavTest', $this->file('pages', 'Après DavTest.md')->tag);
        $this->assertNull($this->pages->typeOf('AvantDavTest'));
        $this->assertSame('Après-DavTest', $this->getWiki()->services->get(TagRename::class)->target('AvantDavTest'));
        $this->getWiki()->services->get(RewriteRenamedTagHandler::class)(new RewriteRenamedTag('AvantDavTest', 'Après-DavTest'));
        $this->files->startNewRequest();
        $this->assertSame('[avant](Après%20DavTest)', $this->file('pages', 'LienDavTest.md')->get());
        try {
            $this->files->create('pages', 'AvantDavTest.md', 'somebody else');
            $this->fail('a new file took the former tag');
        } catch (BadRequest) {
        }
    }

    public function testSomebodyWhoOnlyWritesCannotRenameAndAnEntryCarriesItsNewTag(): void
    {
        $this->files->create('pages', 'FixeDavTest.md', 'x');
        $this->files->create($this->folder, 'Atelier DavTest.md', "---\nbf_ville: Lyon\n---\nVenez.\n");
        self::actAs(self::OTHER);
        try {
            $this->file('pages', 'FixeDavTest.md')->setName('Autre DavTest.md');
            $this->fail('somebody else renamed the page');
        } catch (Forbidden) {
        }
        $this->assertSame('page', $this->pages->typeOf('FixeDavTest'));

        self::actAs(self::WRITER);
        $this->file($this->folder, 'Atelier DavTest.md')->setName('Stage DavTest.md');
        $this->files->startNewRequest();
        $this->assertSame(['Stage-DavTest', 'Lyon'], [$this->stored('Stage-DavTest')['tag'], $this->stored('Stage-DavTest')['bf_ville']]);
    }

    public function testAConflictCopyLeavesThePageItsAddress(): void
    {
        $this->files->create('pages', 'DebatDavTest.md', 'version du wiki');
        $db = $this->getWiki()->services->get(\YesWiki\Kernel\Service\DbService::class);
        $db->query("UPDATE {$db->prefixTable('pages')} SET time = '2026-01-02 03:04:05' WHERE tag = 'DebatDavTest'");
        $this->file('pages', 'DebatDavTest.md')->setName('DebatDavTest.conflict.md');
        $this->assertSame('2026-01-02 03:04:05', $this->file('pages', 'DebatDavTest.conflict.md')->time);
        $this->file('pages', 'DebatDavTest.md')->put('version du client');

        $this->assertSame('version du client', $this->stored('DebatDavTest')['content']);
        $this->assertSame('version du wiki', $this->file('pages', 'DebatDavTest.conflict.md')->get());
    }

    public function testWikilinksAreStoredAsWikiLinksAndTheFileComesBackAsSent(): void
    {
        $this->files->create('pages', 'La cible DavTest.md', 'x');
        $sent = "[[La cible DavTest|ici]] `[[code]]`\n";
        $this->files->create('pages', 'SourceDavTest.md', $sent);

        $this->assertSame("[ici](La-cible-DavTest) `[[code]]`\n", $this->stored('SourceDavTest')['content']);
        $this->assertSame($sent, $this->file('pages', 'SourceDavTest.md')->get());

        self::actAs(self::OTHER);
        $this->assertSame("[ici](La%20cible%20DavTest) `[[code]]`\n", $this->file('pages', 'SourceDavTest.md')->get());
    }

    public function testALinkToAHeadingKeepsItsAnchorAndALinkToABlockLosesIt(): void
    {
        $this->files->create('pages', 'La cible DavTest.md', 'x');
        $this->files->create('pages', 'SourceDavTest.md', implode(' ', [
            '[[La cible DavTest#Écrire, c’est déjà publier|a]]',
            '[[La cible DavTest#^bloc12]]',
            '[[#Mon titre]]',
            '[[#^bloc12]]',
            '[b](La%20cible%20DavTest.md#Mon%20titre)',
            '[c](La-cible-DavTest#toc-mon-titre)',
        ]));

        $this->assertSame(implode(' ', [
            '[a](La-cible-DavTest#toc-écrire-cest-déjà-publier)',
            '[La cible DavTest](La-cible-DavTest)',
            '[Mon titre](#toc-mon-titre)',
            '[[#^bloc12]]',
            '[b](La-cible-DavTest#toc-mon-titre)',
            '[c](La-cible-DavTest#toc-mon-titre)',
        ]), $this->stored('SourceDavTest')['content']);
    }

    public function testAPagesKeywordsAreTheTagsOfItsNote(): void
    {
        $this->files->create('pages', 'SourceDavTest.md', "---\ntags:\n  - jardin\n  - \"#projet/2026\"\naliases:\n  - autre nom\n---\nTexte\n");
        $this->assertSame(['jardin', 'projet/2026'], $this->stored('SourceDavTest')['keywords']);

        self::actAs(self::OTHER);
        $this->assertSame("---\ntags:\n  - jardin\n  - projet/2026\naliases:\n  - \"autre nom\"\n---\nTexte\n", $this->file('pages', 'SourceDavTest.md')->get());

        self::actAs(self::adminName());
        $this->files->write($this->file('pages', 'SourceDavTest.md'), "---\nkeywords: potager\n---\nTexte\n");
        $this->assertSame(['potager'], $this->stored('SourceDavTest')['keywords']);
        $this->files->write($this->file('pages', 'SourceDavTest.md'), "---\ntags: []\n---\nTexte\n");
        $this->assertSame([], $this->stored('SourceDavTest')['keywords'] ?? []);
    }

    public function testSavesInARowMakeOneRevisionPerPerson(): void
    {
        $this->files->create('pages', 'SuiteDavTest.md', 'un');
        foreach (['deux', 'trois'] as $text) {
            $this->file('pages', 'SuiteDavTest.md')->put($text);
        }
        $this->assertCount(1, $this->pagesLike('SuiteDavTest'));

        self::actAs(self::OTHER);
        $this->file('pages', 'SuiteDavTest.md')->put('quatre');
        $this->assertCount(2, $this->pagesLike('SuiteDavTest'));
    }

    public function testAnEntryIsPropertiesAndItsLongText(): void
    {
        $this->files->create($this->folder, 'Atelier DavTest.md', "---\nbf_ville: Lyon\nstatut: brouillon\n---\nVenez.\n");
        $stored = $this->stored('Atelier-DavTest');

        $this->assertSame(['Atelier DavTest', 'Lyon', "Venez.\n"], [$stored['bf_titre'], $stored['bf_ville'], $stored['bf_description']]);
        $this->assertArrayNotHasKey('statut', $stored);
        self::actAs(self::WRITER);
        $this->assertStringContainsString('statut: brouillon', $this->file($this->folder, 'Atelier DavTest.md')->get());
    }

    public function testAMissingPropertyIsKeptAndAnEmptyOneIsCleared(): void
    {
        $this->files->create($this->folder, 'VilleDavTest.md', "---\nbf_ville: Lyon\n---\nx");
        $this->file($this->folder, 'VilleDavTest.md')->put('y');
        $this->assertSame('Lyon', $this->stored('VilleDavTest')['bf_ville']);

        $this->file($this->folder, 'VilleDavTest.md')->put("---\nbf_ville:\n---\ny");
        $this->assertSame('', $this->stored('VilleDavTest')['bf_ville']);
    }

    public function testHiddenFieldsAndPasswordsStayInTheWikiUnchanged(): void
    {
        $this->files->create($this->folder, 'SecretDavTest.md', 'x');
        $this->pages->save('SecretDavTest', ['bf_secret' => 'caché', 'bf_code' => 'empreinte'] + $this->stored('SecretDavTest'), '', true);
        $file = $this->file($this->folder, 'SecretDavTest.md');
        $this->assertStringNotContainsString('caché', $file->get());
        $this->assertStringNotContainsString('empreinte', $file->get());

        $file->put("---\nbf_secret: volé\nbf_code: volé\n---\nnouveau");
        $stored = $this->stored('SecretDavTest');
        $this->assertSame(['caché', 'empreinte', 'nouveau'], [$stored['bf_secret'], $stored['bf_code'], $stored['bf_description']]);
    }

    public function testAnUnreadablePageIsAbsentAndAReadOnlyOneRefusesAWrite(): void
    {
        $this->files->create('pages', 'FermeDavTest.md', 'x');
        $acls = $this->getWiki()->services->get(AclService::class);
        $acls->save('FermeDavTest', 'write', self::WRITER);
        self::actAs(self::OTHER);
        try {
            $this->file('pages', 'FermeDavTest.md')->put('y');
            $this->fail('a read-only page was written');
        } catch (Forbidden) {
            $this->assertSame('x', $this->stored('FermeDavTest')['content']);
        }

        $acls->save('FermeDavTest', 'read', self::WRITER);
        $this->assertNull($this->files->find('pages', 'FermeDavTest.md'));
        $this->assertNotContains('FermeDavTest', array_map(static fn (ContentFile $file): string => $file->tag, $this->files->all('pages')));
    }

    public function testOnlyTheOwnerDeletesAndTheSameNameBringsThePageBack(): void
    {
        $this->files->create('pages', 'CorbeilleDavTest.md', 'avant');
        self::actAs(self::OTHER);
        try {
            $this->file('pages', 'CorbeilleDavTest.md')->delete();
            $this->fail('somebody else deleted the page');
        } catch (Forbidden) {
        }

        self::actAs(self::WRITER);
        $this->file('pages', 'CorbeilleDavTest.md')->delete();
        $this->assertNull($this->files->find('pages', 'CorbeilleDavTest.md'));
        $this->assertNotNull($this->getWiki()->services->get(Trash::class)->record('CorbeilleDavTest'));

        $this->files->create('pages', 'CorbeilleDavTest.md', 'après');
        $this->assertSame('après', $this->stored('CorbeilleDavTest')['content']);
        $this->assertNull($this->getWiki()->services->get(Trash::class)->record('CorbeilleDavTest'));
    }

    /** @return iterable<string, array{string}> */
    public static function valuesNoFieldHolds(): iterable
    {
        yield 'words for a date' => ['bf_jour: demain matin'];
        yield 'a date the other way round' => ['bf_jour: 02/01/2027'];
        yield 'an email without its domain' => ['bf_mail: quelquun'];
        yield 'a script for a link' => ['bf_lien: "javascript:alert(1)"'];
        yield 'words for a number' => ['bf_nombre: douze'];
        yield 'a text too long' => ['bf_court: beaucoup trop long'];
        yield 'a choice the list lacks' => ['bf_niveau: Inconnu'];
    }

    #[DataProvider('valuesNoFieldHolds')]
    public function testAValueItsFieldCannotHoldIsRefusedAndTheEntryStays(string $line): void
    {
        $name = substr($line, 0, (int)strpos($line, ':'));
        $good = "---\nbf_jour: 2027-01-31\nbf_mail: a@example.org\nbf_lien: https://example.org\nbf_nombre: 12.5\nbf_court: court\nbf_niveau: Très facile\n---\n";
        $this->files->create($this->folder, 'ValeursDavTest.md', $good);
        $before = $this->stored('ValeursDavTest');
        $this->assertSame('facile', $before['bf_niveau']);
        try {
            $this->file($this->folder, 'ValeursDavTest.md')->put("---\nbf_ville: Lyon\n{$line}\n---\n");
            $this->fail('the value was accepted');
        } catch (BadRequest $refused) {
            $this->assertStringContainsString($name, $refused->getMessage());
        }
        $this->assertSame($before[$name], $this->stored('ValeursDavTest')[$name]);
        $this->assertSame('', $this->stored('ValeursDavTest')['bf_ville'] ?? '');
    }

    public function testBrokenPropertiesAreRefusedWithTheReason(): void
    {
        $this->expectException(BadRequest::class);
        $this->files->create('pages', 'CasseDavTest.md', "---\na: [b\n---\n");
    }

    public function testATextThatIsNotUtf8LeavesThePageAsItWas(): void
    {
        $this->files->create('pages', 'LatinDavTest.md', 'avant');
        try {
            $this->file('pages', 'LatinDavTest.md')->put("\xE9t\xE9");
            $this->fail('a Latin-1 text was saved');
        } catch (BadRequest) {
            $this->assertSame('avant', $this->stored('LatinDavTest')['content']);
        }
    }

    public function testAnApplicationIsToldTheFieldsOfTheFormsItsPersonMayAddTo(): void
    {
        $described = fn (): array => array_column($this->getWiki()->services->get(EntryForms::class)->all(), null, 'folder');
        $form = $described()[ContentFiles::FORMS . '/' . $this->folder];
        $fields = array_column($form['fields'], null, 'name');

        $this->assertSame(['bf_titre', 'bf_description', true], [$form['title'], $form['body'], $form['complete']]);
        $this->assertArrayNotHasKey('bf_secret', $fields);
        $this->assertArrayNotHasKey('bf_code', $fields);
        $this->assertSame(['date', 'email', 'url', 'number', 'text', 'one', 'long', 'image', 'file'], array_map(fn (string $name): string => $fields[$name]['type'], ['bf_jour', 'bf_mail', 'bf_lien', 'bf_nombre', 'bf_court', 'bf_niveau', 'bf_description', 'imagebf_photo', 'fichierbf_doc']));
        $this->assertSame(['value' => 'facile', 'label' => 'Très facile'], $fields['bf_niveau']['choices'][0]);
        $this->assertSame(5, $fields['bf_court']['max']);
        $this->assertSame(['image/*', '.pdf'], [$fields['imagebf_photo']['accept'], $fields['fichierbf_doc']['accept']]);
        $this->assertArrayNotHasKey(ContentFiles::PAGES, $described());

        $forms = $this->getWiki()->services->get(FormManager::class);
        self::actAs(self::adminName());
        $forms->update(['create_access' => '@admins'] + $forms->getOne(self::FORM_ID));
        $this->files->startNewRequest();
        self::actAs(self::WRITER);
        $this->assertArrayNotHasKey(ContentFiles::FORMS . '/' . $this->folder, $described());
    }

    public function testTheFormsAreFoldersInsideFormsAndAnEntryLinksItsFilesFromThere(): void
    {
        $vault = new Vault($this->files, $this->getWiki()->services->get(AttachedFiles::class));
        $forms = new FormsFolder($this->files);
        $names = static fn (array $nodes): array => array_map(static fn (INode $node): string => $node->getName(), $nodes);
        $this->sent('ma photo DavTest.gif');
        $this->files->create($this->folder, 'LienDavTest.md', "---\nbf_titre: LienDavTest\n---\n![[ma photo DavTest.gif]]");
        self::actAs(self::OTHER);

        $this->assertSame([ContentFiles::PAGES, ContentFiles::FORMS, AttachedFiles::FOLDER], $names($vault->getChildren()));
        $this->assertInstanceOf(FormsFolder::class, $vault->getChild(ContentFiles::FORMS));
        $this->assertContains($this->folder, $names($forms->getChildren()));
        $this->assertNotContains(ContentFiles::PAGES, $names($forms->getChildren()));
        $this->assertStringContainsString('](../../files/ma%20photo%20DavTest.gif)', $forms->getChild($this->folder)->getChild('LienDavTest.md')->get());
        $this->expectException(NotFound::class);
        $vault->getChild($this->folder);
    }

    private function sent(string $name, string $bytes = 'GIF89a'): string
    {
        $services = $this->getWiki()->services;
        (new FilesFolder($services->get(AttachedFiles::class), $this->files))->createFile($name, $bytes);

        return (string)$services->get(AttachedFiles::class)->find($name)?->tag;
    }

    #[DataProvider('writtenFiles')]
    public function testAPictureFieldNamesAFileOfTheFolder(string $written): void
    {
        $tag = $this->sent('ma photo DavTest.gif');
        $acls = $this->getWiki()->services->get(AclService::class);
        self::actAs(self::OTHER);
        $this->assertFalse($acls->hasAccess('read', $tag));
        self::actAs(self::WRITER);
        $this->files->create($this->folder, 'PhotoDavTest.md', "---\nimagebf_photo: '{$written}'\n---\n");

        $this->assertStringEndsWith('api/files/' . rawurlencode($tag) . '/download', $this->stored('PhotoDavTest')['imagebf_photo']);
        self::actAs(self::OTHER);
        $this->assertTrue($acls->hasAccess('read', $tag));
        $this->assertStringContainsString('imagebf_photo: "[[ma photo DavTest.gif]]"', $this->file($this->folder, 'PhotoDavTest.md')->get());
        self::actAs(self::WRITER);
        $this->file($this->folder, 'PhotoDavTest.md')->put("---\nbf_ville: Lyon\n---\n");
        $this->assertNotSame('', $this->stored('PhotoDavTest')['imagebf_photo']);
        $this->file($this->folder, 'PhotoDavTest.md')->put("---\nimagebf_photo: \n---\n");
        $this->assertSame('', $this->stored('PhotoDavTest')['imagebf_photo'] ?? '');
    }

    /** @return array<string, array{string}> */
    public static function writtenFiles(): array
    {
        return ['link' => ['[[ma photo DavTest.gif]]'], 'shown' => ['![[files/ma photo DavTest.gif|200]]'], 'markdown' => ['![x](../files/ma%20photo%20DavTest.gif)'], 'name' => ['ma photo DavTest.gif']];
    }

    public function testAnEntrySentBeforeItsPictureTakesItOnceItArrives(): void
    {
        $text = "---\nimagebf_photo: '[[tard DavTest.gif]]'\n---\nBonjour\n";
        $this->files->create($this->folder, 'TardDavTest.md', $text);
        $this->assertSame('', $this->stored('TardDavTest')['imagebf_photo'] ?? '');
        $this->assertSame($text, $this->file($this->folder, 'TardDavTest.md')->get());

        $tag = $this->sent('tard DavTest.gif');
        $this->assertStringContainsString("api/files/{$tag}/download", $this->stored('TardDavTest')['imagebf_photo']);
        $this->assertSame([], $this->getWiki()->services->get(FileNames::class)->missing('TardDavTest'));
    }

    public function testAnOlderUploadAndAnotherSitesPictureStayAsTheyAre(): void
    {
        $this->files->create($this->folder, 'AncienDavTest.md', "---\nimagebf_photo: https://example.org/vue\n---\n");
        $this->assertSame('https://example.org/vue', $this->stored('AncienDavTest')['imagebf_photo']);
        $older = 'AncienDavTest_imagebf_photo_vue.gif';
        $storage = $this->getWiki()->services->get(\YesWiki\Files\Service\Storage::class);
        $path = rtrim($this->getWiki()->services->get(\YesWiki\Files\Service\AttachedFilePaths::class)->uploadPath(), '/') . '/' . $older;
        $storage->write($path, 'GIF89a');
        try {
            $this->pages->save('AncienDavTest', ['imagebf_photo' => $older] + $this->stored('AncienDavTest'));
            $file = $this->file($this->folder, 'AncienDavTest.md');
            $this->assertStringContainsString("imagebf_photo: {$older}", $file->get());
            $file->put((string)preg_replace('/^bf_ville:.*$/m', 'bf_ville: Lyon', $file->get()));
            $this->assertSame(['Lyon', $older], [$this->stored('AncienDavTest')['bf_ville'], $this->stored('AncienDavTest')['imagebf_photo']]);
        } finally {
            $storage->delete($path);
        }
    }

    #[DataProvider('wrongFiles')]
    public function testAFieldRefusesAFileItCannotHold(string $property, string $refusal): void
    {
        $this->sent('vue DavTest.gif');
        $this->expectException(BadRequest::class);
        $this->expectExceptionMessage(_t($refusal, ['types' => '.pdf']));
        $this->files->create($this->folder, 'RefusDavTest.md', "---\n{$property}\n---\n");
    }

    /** @return array<string, array{string, string}> */
    public static function wrongFiles(): array
    {
        return [
            'no file' => ['imagebf_photo: bonjour', 'WEBDAV_VALUE_NOT_A_FILE'],
            'no picture' => ["imagebf_photo: '[[texte.pdf]]'", 'WEBDAV_VALUE_NOT_A_PICTURE'],
            'wrong type' => ["fichierbf_doc: '[[vue DavTest.gif]]'", 'WEBDAV_VALUE_WRONG_FILE_TYPE'],
        ];
    }

    public function testARequiredPictureMustComeFirst(): void
    {
        $forms = $this->getWiki()->services->get(FormManager::class);
        self::actAs(self::adminName());
        $form = (array)$forms->getOne(self::FORM_ID);
        $forms->update(['template' => self::fieldLine('texte', 'bf_titre') . "\n" . self::fieldLine('image', 'bf_photo', '', '', [8 => '1'])] + $form);
        $this->files->startNewRequest();
        self::actAs(self::WRITER);
        $text = "---\nimagebf_photo: '[[exigee DavTest.gif]]'\n---\n";
        try {
            $this->files->create($this->folder, 'ExigeeDavTest.md', $text);
            $this->fail('the entry was taken without its picture');
        } catch (BadRequest $refused) {
            $this->assertStringContainsString('exigee DavTest.gif', $refused->getMessage());
        }
        $this->sent('exigee DavTest.gif');
        $this->files->create($this->folder, 'ExigeeDavTest.md', $text);
        $this->assertStringContainsString('api/files/', $this->stored('ExigeeDavTest')['imagebf_photo']);
    }

    public function testOnlyMarkdownIsAccepted(): void
    {
        $this->expectException(Forbidden::class);
        $this->files->create('pages', 'imageDavTest.png', 'x');
    }
}
