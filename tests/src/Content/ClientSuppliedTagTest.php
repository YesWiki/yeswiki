<?php

namespace YesWiki\Test\Content;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use YesWiki\Content\Api\PageApiController;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Entity\Translations;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Files\Service\AttachedFilePaths;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** Page names and translations sent by a client. */
class ClientSuppliedTagTest extends YesWikiTestCase
{
    private const FORM_ID = '999917';
    private const ACCOUNT = 'Client Supplied "Tag" <b>';
    private const ENTRY = 'client-supplied-tag-entry';

    private YesWikiRuntime $wiki;
    private PageManager $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->wiki = $this->getWiki();
        $this->pages = $this->wiki->services->get(PageManager::class);
        $this->wiki->services->get(FormManager::class)->create([
            'id' => self::FORM_ID,
            'label' => 'Client supplied tag form',
            'template' => '',
            'condition' => '',
        ]);
    }

    protected function tearDown(): void
    {
        $this->pages->deleteOrphaned(self::ACCOUNT);
        $this->pages->deleteOrphaned(self::ENTRY);
        $this->wiki->services->get(FormManager::class)->delete(self::FORM_ID);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function unreachableTags(): array
    {
        return [
            'parent folder' => ['../ClientSuppliedTag'],
            'markup' => ['Pn"><svg onload=alert(1)>'],
            'trailing newline' => ["ClientSuppliedTag\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreachableTags')]
    public function testAPageCannotBeCreatedUnderIt(string $tag): void
    {
        try {
            $this->pages->save($tag, [PageBody::CONTENT => 'x'], '', true);
            $this->fail('the name should have been refused');
        } catch (\InvalidArgumentException $refused) {
            $this->assertStringContainsString(_t('INCORRECT_PAGENAME'), $refused->getMessage());
        }
        $this->assertFalse($this->pages->tagExists($tag));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreachableTags')]
    public function testAnEntryCannotBeCreatedUnderIt(string $tag): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->wiki->services->get(EntryManager::class)->create(self::FORM_ID, [
            'antispam' => 1,
            'bf_titre' => 'whatever',
            'tag' => $tag,
        ]);
    }

    public function testTheApiAnswersThatTheNameIsWrong(): void
    {
        self::actAs(self::adminName());
        $response = $this->wiki->services->get(PageApiController::class)
            ->savePage(Request::create('/', 'POST', ['body' => 'x']), 'Pn"><svg onload=alert(1)>');

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testAnAccountKeepsItsFreeName(): void
    {
        $this->pages->save(self::ACCOUNT, [], '', true, null, PageType::USER);

        $this->assertTrue($this->pages->tagExists(self::ACCOUNT));
    }

    public function testALinkToAnOldBadNameStaysInItsAttribute(): void
    {
        $url = $this->wiki->services->get(UrlFormatter::class)->href('revisions', 'Pn"\'><svg onload=alert(1)>');

        $this->assertDoesNotMatchRegularExpression('/["\'<>]/', $url);
    }

    public function testANewUploadNeverLeavesTheUploadFolder(): void
    {
        $paths = $this->wiki->services->get(AttachedFilePaths::class);
        $context = $this->wiki->services->get(PageContext::class);
        $before = $context->getTag();
        try {
            foreach (['../X', '..\\X', '..'] as $tag) {
                $context->setTag($tag);
                $this->assertSame('', $paths->fullFilename('note.txt', true), $tag);
            }
            $context->setTag('GoodName');
            $this->assertStringContainsString('GoodName_note_', $paths->fullFilename('note.txt', true));
        } finally {
            $context->setTag($before);
        }
    }

    public function testPostedTranslationsAreNotStored(): void
    {
        $entry = $this->wiki->services->get(EntryManager::class)->create(self::FORM_ID, [
            'antispam' => 1,
            'bf_titre' => 'Client supplied tag entry',
            'tag' => self::ENTRY,
            Translations::BODY_KEY => ['fr' => ['bf_titre' => '<img src=x onerror=alert(1)>']],
        ]);

        $stored = $this->pages->getOne($entry['tag'], null, false, true);
        $this->assertNotNull($stored);
        $this->assertStringNotContainsString('onerror', (string)json_encode($stored['body']));
    }
}
