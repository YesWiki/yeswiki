<?php

namespace YesWiki\Test\WebDav;

use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\INode;
use YesWiki\Content\Service\ListManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Render\Service\TemplateOverrides;
use YesWiki\Test\Core\YesWikiTestCase;
use YesWiki\WebDav\Entity\BuiltFolder;
use YesWiki\WebDav\Entity\Vault;
use YesWiki\WebDav\Service\AttachedFiles;
use YesWiki\WebDav\Service\ContentFiles;
use YesWiki\WebDav\Service\ListFiles;
use YesWiki\WebDav\Service\TemplateFiles;

require_once 'tests/YesWikiTestCase.php';

/** The lists and the templates read and written as Markdown files. */
class BuiltFilesTest extends YesWikiTestCase
{
    private const READER = 'BuiltFilesReader';
    private const LIST = 'ListeBuiltFilesTest';
    private const NEW_LIST = 'ListeBuiltFilesNeuve';
    private const PATH = 'builtfilestest/carte.twig';

    private BuiltFolder $lists;
    private BuiltFolder $templates;

    protected function setUp(): void
    {
        parent::setUp();
        $services = $this->getWiki()->services;
        $services->get(UserManager::class)->getOneByName(self::READER)
            ?: $services->get(UserManager::class)->create(self::READER, 'builtfilesreader@example.org', bin2hex(random_bytes(8)));
        self::actAs(self::adminName());
        $services->get(ListManager::class)->create('Niveaux', [
            ['id' => 1, 'label' => 'Facile', 'children' => [['id' => 'doux', 'label' => 'Très facile']], 'icon' => ['source' => 'sprite', 'value' => 'leaf']],
            ['id' => 'dur', 'label' => 'Difficile'],
        ], self::LIST);
        $this->lists = new BuiltFolder($services->get(ListFiles::class));
        $this->templates = new BuiltFolder($services->get(TemplateFiles::class));
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        self::actAs(self::adminName());
        foreach ([self::LIST, self::NEW_LIST] as $list) {
            $services->get(PageManager::class)->deleteOrphaned($list);
        }
        $services->get(TemplateOverrides::class)->delete(self::PATH);
        $user = $services->get(UserManager::class)->getOneByName(self::READER);
        if ($user !== null) {
            $services->get(UserManager::class)->delete($user);
        }
        self::actAs(null);
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function nodes(string $list): array
    {
        $manager = $this->getWiki()->services->get(ListManager::class);
        $manager->startNewRequest();

        return $manager->getUntranslated($list)['nodes'] ?? [];
    }

    public function testAListIsItsTitleAndOneLinePerValue(): void
    {
        $this->assertSame("---\ntitle: Niveaux\n---\n- 1: Facile\n    - doux: Très facile\n- dur: Difficile\n", $this->lists->getChild(self::LIST . '.md')->get());
    }

    public function testAChangedListKeepsWhatTheFileDoesNotSay(): void
    {
        $this->lists->getChild(self::LIST . '.md')->put("---\ntitle: Paliers\n---\n- dur: Ardu\n\t- pire: Extrême\n- 1: Simple\n");

        $this->assertEquals([
            ['id' => 'dur', 'label' => 'Ardu', 'children' => [['id' => 'pire', 'label' => 'Extrême', 'children' => []]]],
            ['id' => 1, 'label' => 'Simple', 'children' => [], 'icon' => ['source' => 'sprite', 'value' => 'leaf']],
        ], $this->nodes(self::LIST));
        $this->assertStringStartsWith("---\ntitle: Paliers\n---\n", $this->lists->getChild(self::LIST . '.md')->get());
    }

    public function testALineThatIsNotAValueIsRefusedAndTheListStays(): void
    {
        try {
            $this->lists->getChild(self::LIST . '.md')->put("- dur: Ardu\nun texte libre\n");
            $this->fail('a free text was saved');
        } catch (BadRequest $refusal) {
            $this->assertStringContainsString('un texte libre', $refusal->getMessage());
            $this->assertCount(2, $this->nodes(self::LIST));
        }
    }

    public function testOnlyTheAdministrationAddsAList(): void
    {
        $this->lists->createFile(self::NEW_LIST . '.md', "- a: Un\n");
        $this->assertSame([['id' => 'a', 'label' => 'Un', 'children' => []]], $this->nodes(self::NEW_LIST));
        $this->lists->getChild(self::NEW_LIST . '.md')->delete();
        $this->assertFalse($this->lists->childExists(self::NEW_LIST . '.md'));

        self::actAs(self::READER);
        $this->expectException(Forbidden::class);
        $this->lists->createFile(self::NEW_LIST . '.md', "- a: Un\n");
    }

    public function testATemplateIsItsPathAndItsTwigInACodeBlock(): void
    {
        $name = 'builtfilestest.carte.md';
        $twig = "{# carte #}\n<p>{{ title }}</p>\n";
        $this->templates->createFile($name, "---\npath: " . self::PATH . "\n---\n```twig\n{$twig}\n```\n");

        $this->assertSame($twig, $this->getWiki()->services->get(TemplateOverrides::class)->read(self::PATH));
        $this->assertSame("---\npath: " . self::PATH . "\n---\n```twig\n{$twig}\n```\n", $this->templates->getChild($name)->get());
        $this->templates->getChild($name)->put("```twig\n<b>{{ title }}</b>\n```\n");
        try {
            $this->templates->getChild($name)->put("```twig\n{% if %}\n```\n");
            $this->fail('broken Twig was saved');
        } catch (BadRequest) {
            $this->assertSame('<b>{{ title }}</b>', $this->getWiki()->services->get(TemplateOverrides::class)->read(self::PATH));
        }
        $this->expectException(BadRequest::class);
        $this->templates->createFile('autre.md', "---\npath: " . self::PATH . "\n---\nx");
    }

    public function testOnlyTheAdministrationSeesTheTemplates(): void
    {
        $services = $this->getWiki()->services;
        $services->get(TemplateOverrides::class)->save(self::PATH, 'x');
        $vault = new Vault($services->get(ContentFiles::class), $services->get(AttachedFiles::class), [$services->get(ListFiles::class), $services->get(TemplateFiles::class)]);
        $names = static fn (array $nodes): array => array_map(static fn (INode $node): string => $node->getName(), $nodes);

        $this->assertSame(['pages', 'forms', 'lists', 'templates', 'files'], $names($vault->getChildren()));
        $this->assertContains('builtfilestest.carte.md', $names($this->templates->getChildren()));
        self::actAs(self::READER);
        $services->get(ContentFiles::class)->startNewRequest();
        $this->assertSame(['pages', 'forms', 'lists', 'files'], $names($vault->getChildren()));
        $this->assertSame([], $this->templates->getChildren());
        $this->expectException(Forbidden::class);
        $this->templates->createFile('builtfilestest.carte.md', "---\npath: " . self::PATH . "\n---\nx");
    }
}
