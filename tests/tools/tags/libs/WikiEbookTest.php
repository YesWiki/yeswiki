<?php

namespace YesWiki\Test\Tags\Libs;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** Checks which images and links of a chapter end up in the ebook. */
class WikiEbookTest extends YesWikiTestCase
{
    private const IMAGE = 'files/WikiEbookTest image.png';
    private const PRIVATE_IMAGE = 'private/WikiEbookTest.png';
    private const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private $documentRoot;

    protected function setUp(): void
    {
        $GLOBALS['wiki'] = $this->getWiki();
        $this->documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = getcwd();
        include_once 'tools/tags/libs/WikiEbook.php';
        file_put_contents(self::IMAGE, base64_decode(self::PIXEL));
        file_put_contents(self::PRIVATE_IMAGE, base64_decode(self::PIXEL));
    }

    protected function tearDown(): void
    {
        @unlink(self::IMAGE);
        @unlink(self::PRIVATE_IMAGE);
        $_SERVER['DOCUMENT_ROOT'] = $this->documentRoot;
    }

    public static function servedImages(): array
    {
        return [
            'relative' => ['https://wiki.example/?', 'files/WikiEbookTest%20image.png'],
            'from the domain root' => ['https://wiki.example/?', '/files/WikiEbookTest%20image.png'],
            'full url' => ['https://wiki.example/?', 'https://wiki.example/files/WikiEbookTest%20image.png'],
            'full url with a script name' => ['https://wiki.example/wakka.php?wiki=', 'https://wiki.example/files/WikiEbookTest%20image.png?v=1'],
            'wiki in a subfolder' => ['https://example.org/wiki/?', '/wiki/files/WikiEbookTest%20image.png'],
        ];
    }

    #[DataProvider('servedImages')]
    public function testImagesOfTheWikiAreEmbedded(string $baseUrl, string $source): void
    {
        $this->assertStringContainsString('images/', $this->chapter($baseUrl, "<img src=\"$source\" />"));
    }

    public function testOtherLocalFilesAreNot(): void
    {
        foreach ([self::PRIVATE_IMAGE, 'files/../' . self::PRIVATE_IMAGE, '/' . self::PRIVATE_IMAGE, 'https://wiki.example/' . self::PRIVATE_IMAGE, 'file://' . getcwd() . '/' . self::PRIVATE_IMAGE, 'wakka.config.php'] as $source) {
            $this->assertFalse((new \WikiEbook('https://wiki.example/?'))->getImage($source), $source);
        }
    }

    public function testAPrivateAddressIsNeverContacted(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($server, false);

        $chapter = $this->chapter('https://wiki.example/?', "<style>p { background: url(http://$address/a.png) }</style><img src=\"http://$address/b.png\" /><link rel=\"stylesheet\" type=\"text/css\" href=\"http://$address/c.css\" />");

        $this->assertFalse(@stream_socket_accept($server, 0), 'the server got a connection');
        $this->assertStringNotContainsString('<img', $chapter);
        fclose($server);
    }

    public function testALinkTagDoesNotPutAFileInTheBook(): void
    {
        $book = new \WikiEbook('https://wiki.example/?');
        $book->addChapter('One', 'one.html', '<html><head></head><body><link type="text/plain" href="/composer.json" /><p>a</p></body></html>', false, \EPub::EXTERNAL_REF_ADD);

        $this->assertNotContains('/composer.json', $book->getFileList());
    }

    private function chapter(string $baseUrl, string $body): string
    {
        $book = new class($baseUrl) extends \WikiEbook {
            public function process(string $chapter): string
            {
                $this->processChapterExternalReferences($chapter);

                return $chapter;
            }
        };

        return $book->process("<html><head><title>t</title></head><body>$body</body></html>");
    }
}
