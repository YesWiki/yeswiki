<?php

/** `image_shape` tells a print template whether an image is landscape, square or portrait, whatever address the image is given by. */

namespace YesWiki\Test\Render;

use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

class ImageShapeTest extends YesWikiTestCase
{
    private const STORED = 'image-shape-probe_portrait.png';

    private ?string $fileTag = null;

    protected function tearDown(): void
    {
        if ($this->fileTag !== null) {
            $this->getWiki()->services->get(PageManager::class)->deleteOrphaned($this->fileTag);
        }
        $path = FileManager::STORAGE_DIR . '/' . self::STORED;
        if (file_exists($path)) {
            unlink($path);
        }
        parent::tearDown();
    }

    private function shapeOf(string $url): string
    {
        return $this->getWiki()->services->get(TemplateEngine::class)->renderFromString('{{ image_shape(url) }}', ['url' => $url]);
    }

    public function testAFileGivenByItsDownloadAddressIsMeasured(): void
    {
        if (!is_dir(FileManager::STORAGE_DIR) || !function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('no file storage or no GD on this install');
        }
        $image = imagecreatetruecolor(20, 40);
        imagepng($image, FileManager::STORAGE_DIR . '/' . self::STORED);
        $file = $this->getWiki()->services->get(FileManager::class)->create('portrait.png', self::STORED, 'PagePrincipale', (int)filesize(FileManager::STORAGE_DIR . '/' . self::STORED), 'image/png');
        $this->fileTag = (string)$file['tag'];
        $urls = $this->getWiki()->services->get(UrlFormatter::class);

        $this->assertSame('portrait', $this->shapeOf($urls->href('', 'api/files/' . rawurlencode($this->fileTag) . '/download')));
        $this->assertSame('portrait', $this->shapeOf($urls->href('', 'api/files/' . rawurlencode($this->fileTag) . '/download', [], false)));
    }

    public function testAnAddressNoStorageKnowsFallsBackToLandscape(): void
    {
        $this->assertSame('landscape', $this->shapeOf('api/files/no-such-file/download'));
        $this->assertSame('landscape', $this->shapeOf('somewhere/else.png'));
    }
}
