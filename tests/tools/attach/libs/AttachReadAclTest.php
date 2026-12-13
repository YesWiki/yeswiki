<?php

namespace YesWiki\Test\Attach\Libs;

use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\PageManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * The attach, backgroundimage and section actions never print the path of a file whose page the visitor cannot read.
 */
class AttachReadAclTest extends YesWikiTestCase
{
    private const PUBLIC_TAG = 'AttachReadAclTestPublic';
    private const PRIVATE_TAG = 'AttachReadAclTestPrivate';
    private const STAMP = '20260101000000_20260101000000';

    private $wiki;
    private $created = [];
    private $previousTag;
    private $previousPage;
    private $previousUser;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $pageManager = $this->wiki->services->get(PageManager::class);
        $aclService = $this->wiki->services->get(AclService::class);
        $pageManager->save(self::PUBLIC_TAG, 'public', '', true);
        $aclService->save(self::PUBLIC_TAG, 'read', '*');
        $pageManager->save(self::PRIVATE_TAG, 'private', '', true);
        $aclService->save(self::PRIVATE_TAG, 'read', '@admins');
        $this->previousTag = $this->wiki->tag;
        $this->previousPage = $this->wiki->page;
        $this->previousUser = $_SESSION['user'] ?? null;
        unset($_SESSION['user']);

        if (!class_exists('attach')) {
            include 'tools/attach/libs/attach.lib.php';
        }
        $uploadPath = (new \attach($this->wiki))->GetUploadPath();
        foreach ([self::PRIVATE_TAG . '_orgchart_', self::PUBLIC_TAG . '_logo_'] as $prefix) {
            $path = $uploadPath . '/' . $prefix . self::STAMP . '.png';
            file_put_contents($path, 'png');
            $this->created[] = $path;
        }
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->created);
        $pageManager = $this->wiki->services->get(PageManager::class);
        $aclService = $this->wiki->services->get(AclService::class);
        foreach ([self::PUBLIC_TAG, self::PRIVATE_TAG] as $tag) {
            $aclService->delete($tag);
            $pageManager->deleteOrphaned($tag);
        }
        $this->wiki->tag = $this->previousTag;
        $this->wiki->page = $this->previousPage;
        if ($this->previousUser !== null) {
            $_SESSION['user'] = $this->previousUser;
        }
    }

    private function renderOn(?string $tag, string $content): string
    {
        $this->wiki->tag = $tag;
        $this->wiki->page = $tag === null ? null : $this->wiki->services->get(PageManager::class)->getOne($tag);

        return $this->wiki->Format($content);
    }

    public function testAnUnanchoredNameOnANonExistentPageFindsNoFileOfAnotherPage()
    {
        foreach (['.png', 'rgchart.png', 'orgchart.png'] as $name) {
            $html = $this->renderOn('root', '{{attach file="' . $name . '"}}');

            $this->assertStringNotContainsString(self::PRIVATE_TAG . '_orgchart', $html, $name);
        }
    }

    public function testAFileOfAnUnreadablePageIsNotPrintedFromAReadablePage()
    {
        $content = '{{attach file="' . self::PRIVATE_TAG . '/orgchart.png"}}'
            . '{{backgroundimage file="' . self::PRIVATE_TAG . '/orgchart.png"}}{{endbackgroundimage}}'
            . '{{section file="' . self::PRIVATE_TAG . '/orgchart.png"}}x{{end elem="section"}}';

        $html = $this->renderOn(self::PUBLIC_TAG, $content);

        $this->assertStringNotContainsString(self::PRIVATE_TAG . '_orgchart', $html);
    }

    public function testAFileOfAReadablePageIsStillPrinted()
    {
        $html = $this->renderOn(self::PUBLIC_TAG, '{{attach file="logo.png"}}');

        $this->assertStringContainsString(self::PUBLIC_TAG . '_logo_' . self::STAMP . '.png', $html);
    }
}
