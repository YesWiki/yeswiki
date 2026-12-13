<?php

namespace YesWiki\Test\Files;

use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PageManager;
use YesWiki\Files\Service\AttachedFileAccess;
use YesWiki\Files\Service\AttachedFilePaths;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Render\Service\ActionRunner;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A legacy attachment is never printed for a visitor who cannot read the page it belongs to. */
class AttachedFileReadAclTest extends YesWikiTestCase
{
    private const PUBLIC_TAG = 'AttachedFileReadAclPublic';
    private const PRIVATE_TAG = 'AttachedFileReadAclPrivate';
    private const STAMP = '20260101000000_20260101000000';

    /** @var list<string> */
    private array $created = [];
    private string $previousTag = '';

    protected function setUp(): void
    {
        parent::setUp();
        $services = $this->getWiki()->services;
        $pageManager = $services->get(PageManager::class);
        $aclService = $services->get(AclService::class);
        $pageManager->save(self::PUBLIC_TAG, [PageBody::CONTENT => 'public'], '', true);
        $aclService->save(self::PUBLIC_TAG, 'read', '*');
        $pageManager->save(self::PRIVATE_TAG, [PageBody::CONTENT => 'private'], '', true);
        $aclService->save(self::PRIVATE_TAG, 'read', '@admins');
        $this->previousTag = (string)$services->get(PageContext::class)->getTag();
        self::actAs(null);

        $this->store(self::PRIVATE_TAG, 'orgchart');
        $this->store(self::PUBLIC_TAG, 'logo');
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        foreach ($this->created as $path) {
            $services->get(Storage::class)->delete($path);
        }
        foreach ([self::PUBLIC_TAG, self::PRIVATE_TAG] as $tag) {
            $services->get(AclService::class)->delete($tag);
            $services->get(PageManager::class)->deleteOrphaned($tag);
        }
        $services->get(PageContext::class)->setTag($this->previousTag);
        parent::tearDown();
    }

    private function store(string $owner, string $name): void
    {
        $paths = $this->getWiki()->services->get(AttachedFilePaths::class);
        $base = rtrim((string)$paths->config()['upload_path'], '/');
        $path = $paths->isSafeMode()
            ? "{$base}/{$owner}_{$name}_" . self::STAMP . '.png'
            : "{$base}/{$owner}/{$name}_" . self::STAMP . '.png';
        $this->getWiki()->services->get(Storage::class)->write($path, 'png');
        $this->created[] = $path;
    }

    private function attachOn(string $tag, string $file): string
    {
        $services = $this->getWiki()->services;
        $services->get(PageContext::class)->setTag($tag);

        return (string)$services->get(ActionRunner::class)->action('attach', ['file' => $file]);
    }

    public function testAnUnanchoredNameOnANonExistentPageFindsNoFileOfAnotherPage(): void
    {
        foreach (['.png', 'rgchart.png', 'orgchart.png'] as $name) {
            $this->assertStringNotContainsString('orgchart_', $this->attachOn('root', $name), $name);
        }
    }

    public function testAFileOfAnUnreadablePageIsNotPrintedFromAReadablePage(): void
    {
        $this->assertStringNotContainsString('orgchart_', $this->attachOn(self::PUBLIC_TAG, self::PRIVATE_TAG . '/orgchart.png'));
        $this->getWiki()->services->get(PageContext::class)->setTag(self::PUBLIC_TAG);
        $this->assertSame('', $this->getWiki()->services->get(AttachedFileAccess::class)->readableFullFilename(self::PRIVATE_TAG . '/orgchart.png'));
    }

    public function testAFileOfAReadablePageIsStillPrinted(): void
    {
        $this->assertStringContainsString('logo_' . self::STAMP . '.png', $this->attachOn(self::PUBLIC_TAG, 'logo.png'));
    }
}
