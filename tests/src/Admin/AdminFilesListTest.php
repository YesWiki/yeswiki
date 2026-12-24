<?php

namespace YesWiki\Test\Admin;

use Symfony\Component\HttpFoundation\Request;
use YesWiki\Admin\Api\AdminFilesApiController;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The dashboard's list of files, searched and sorted by what their body holds. */
class AdminFilesListTest extends YesWikiTestCase
{
    /** @var list<string> */
    private array $tags = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::actAs(self::adminName());
        foreach (['adminfileslist-b.pdf' => 9, 'adminfileslist-a.pdf' => 10] as $name => $size) {
            $this->tags[] = (string)$this->getWiki()->services->get(FileManager::class)->create($name, $name, '', $size, 'application/pdf')['tag'];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->tags as $tag) {
            $this->getWiki()->services->get(PageManager::class)->deleteOrphaned($tag);
        }
        self::actAs(null);
        parent::tearDown();
    }

    public function testItIsSearchedAndSortedByNameAndBySize(): void
    {
        $this->assertSame(['adminfileslist-a.pdf', 'adminfileslist-b.pdf'], $this->namesSortedBy('name'));
        $this->assertSame(['adminfileslist-b.pdf', 'adminfileslist-a.pdf'], $this->namesSortedBy('size'));
    }

    /** @return list<string> */
    private function namesSortedBy(string $sort): array
    {
        $answer = $this->getWiki()->services->get(AdminFilesApiController::class)
            ->getFiles(new Request(['search' => 'AdminFilesList', 'sort' => $sort, 'dir' => 'asc']));

        return array_column(json_decode((string)$answer->getContent(), true)['files'], 'name');
    }
}
