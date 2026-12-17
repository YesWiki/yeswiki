<?php

namespace YesWiki\Test\Admin;

use Symfony\Component\HttpFoundation\Request;
use YesWiki\Admin\Api\AdminPagesApiController;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Identity\Service\AclService;
use YesWiki\Test\Core\SuggestionFixtures;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';
require_once 'tests/SuggestionFixtures.php';

/** `admin/content` changes the rights and the owner of many contents at once. */
class BulkRightsTest extends YesWikiTestCase
{
    use SuggestionFixtures;

    private const PAGES = ['SuggestTestBulkOne', 'SuggestTestBulkTwo'];

    protected function setUp(): void
    {
        parent::setUp();
        self::actAs(self::adminName());
        $this->createPeople();
        foreach (self::PAGES as $tag) {
            $this->createPage($tag, [PageBody::CONTENT => 'texte']);
        }
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        parent::tearDown();
    }

    public function testOnlyTheChosenRightsAreReplaced(): void
    {
        $this->bulk(['acl_mode' => 'replace', 'write_acl' => self::BOB, 'suggest_acl' => self::CAROL]);

        $this->assertSame(array_fill(0, 2, ['*', self::BOB, self::CAROL]), $this->lists());
    }

    public function testAppendingKeepsWhatWasThereUnlessTheRightWasClosed(): void
    {
        self::service(AclService::class)->save(self::PAGES[1], 'suggest', 'suggestions-closed');

        $this->bulk(['acl_mode' => 'append', 'suggest_acl' => self::CAROL]);

        $rules = array_map(static fn (array $lists): array => preg_split('/\s+/', trim($lists[2])) ?: [], $this->lists());
        $this->assertSame([['+', self::CAROL], [self::CAROL]], $rules);
    }

    public function testTheOwnerChangesAndAnUnknownOneIsRefused(): void
    {
        $refused = $this->bulk(['acl_mode' => 'replace', 'newowner' => 'SuggestTestPersonne']);
        $this->assertStringContainsString('SuggestTestPersonne', $refused);
        $this->assertSame(self::ALICE, $this->row(self::PAGES[0])['owner']);

        $this->bulk(['acl_mode' => 'replace', 'newowner' => self::CAROL]);
        $this->assertSame([self::CAROL, self::CAROL], array_map(fn (string $tag): string => (string)$this->row($tag)['owner'], self::PAGES));
    }

    public function testNothingChosenChangesNothing(): void
    {
        $before = $this->lists();

        $this->assertStringContainsString(_t('ACLS_NO_SELECTED_RIGHTS'), $this->bulk(['acl_mode' => 'replace']));
        $this->assertSame($before, $this->lists());
    }

    /**
     * @param array<string, string> $values
     *
     * @return string the errors
     */
    private function bulk(array $values): string
    {
        $done = new \ArrayObject(['success' => [], 'errors' => []]);
        $run = new \ReflectionMethod(AdminPagesApiController::class, 'bulkChangeAcls');
        $run->invokeArgs(self::service(AdminPagesApiController::class), [Request::create('/', 'POST', $values), self::PAGES, &$done['success'], &$done['errors']]);
        $this->assertSame($done['errors'] === [] ? self::PAGES : [], $done['success']);

        return implode("\n", (array)$done['errors']);
    }

    /** @return list<array{0: string, 1: string, 2: string}> the read, write and suggest lists of each page */
    private function lists(): array
    {
        return array_map(static fn (string $tag): array => array_map(
            static fn (string $privilege): string => (string)(self::service(AclService::class)->load($tag, $privilege)['list'] ?? ''),
            ['read', 'write', 'suggest']
        ), self::PAGES);
    }
}
