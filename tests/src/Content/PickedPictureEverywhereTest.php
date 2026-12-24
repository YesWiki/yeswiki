<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use YesWiki\Content\Api\FileApiController;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\PageSummary;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Service\HttpCacheHeaders;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;
use YesWiki\Render\Service\TemplateHelperService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A picture picked on the wiki shows wherever an uploaded one does, and a browser keeps it. */
class PickedPictureEverywhereTest extends YesWikiTestCase
{
    private const TAG = 'PickedPictureEverywhereTest';

    private static function address(): string
    {
        return self::getWiki()->services->get(UrlFormatter::class)->href('', 'api/files/picked/download', [], false);
    }

    /** @return array<string, array{string}> */
    public static function helpers(): array
    {
        return [
            'resizedImage' => ["{{ resizedImage(url, 30, 20, 'crop')|raw }}"],
            'urlImage' => ["{{ urlImage({fileName: url, width: 30, height: 20, mode: 'crop'})|raw }}"],
        ];
    }

    #[DataProvider('helpers')]
    public function testTemplatesAskForItAtTheirSize(string $template): void
    {
        $this->assertSame(self::address() . '&width=30&height=20&mode=crop', $this->render($template));
    }

    public function testTheCarouselAndTheTimelineShowIt(): void
    {
        $entry = ['tag' => 'X', 'url' => '', 'title' => 'X', 'imagebf_image' => self::address(), 'bf_date_debut_evenement' => '2026-01-01', 'html_data' => ''];
        foreach (['carousel', 'timeline'] as $template) {
            $html = html_entity_decode(self::getWiki()->services->get(TemplateEngine::class)->render("@core/{$template}.twig", ['entries' => [$entry], 'params' => [], 'pager_links' => '', 'withpage' => 'non', 'untitled' => '', 'showLinkInsteadOfUrl' => '', 'years' => ['2026']]));
            $this->assertStringContainsString('url(' . self::address(), $html, $template);
            $this->assertStringNotContainsString('files/http', $html, $template);
        }
    }

    public function testSummariesAndShareCardsShowIt(): void
    {
        $services = self::getWiki()->services;
        $page = ['tag' => self::TAG, 'body' => ['imagebf_image' => self::address()], 'metadatas' => null];
        $this->assertStringContainsString('src="' . htmlspecialchars(self::address() . '&width=300&height=225') . '"', $services->get(PageSummary::class)->image($page));

        $services->get(PageManager::class)->save(self::TAG, ['content' => 'x'], '', true);
        try {
            $services->get(AclService::class)->save(self::TAG, 'read', '*');
            $this->assertSame(self::address() . '&width=600&height=300&mode=crop', $services->get(TemplateHelperService::class)->getImageFromBody($page, '600', '300'));
        } finally {
            $services->get(PageManager::class)->deleteOrphaned(self::TAG);
        }
    }

    public function testABrowserKeepsTheFileButAsksEachTime(): void
    {
        $services = self::getWiki()->services;
        $files = $services->get(FileManager::class);
        $services->get(Storage::class)->write(FileManager::STORAGE_DIR . '/picked-test.txt', 'bytes');
        $tag = (string)$files->create('picked-test.txt', 'picked-test.txt', '', 5, 'text/plain', ['read' => '*', 'write' => '@admins', 'comment' => ''])['tag'];
        try {
            $first = $this->download($tag, []);
            $this->assertSame(200, $first->getStatusCode());
            $this->assertSame('no-cache, private', $first->headers->get('Cache-Control'));

            $again = $this->download($tag, ['HTTP_IF_NONE_MATCH' => (string)$first->getEtag()]);
            $this->assertSame(304, $again->getStatusCode());

            $services->get(AclService::class)->save($tag, 'read', '@admins');
            $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);
            $this->download($tag, ['HTTP_IF_NONE_MATCH' => (string)$first->getEtag()]);
        } finally {
            $files->delete($tag);
        }
    }

    /** @param array<string, string> $server */
    private function download(string $tag, array $server): Response
    {
        $services = self::getWiki()->services;
        $request = Request::create("/api/files/{$tag}/download", 'GET', [], [HttpCacheHeaders::SIGNED_IN_COOKIE => 'x'], [], $server);
        $response = $services->get(FileApiController::class)->downloadFile($request, $tag);
        $services->get(HttpCacheHeaders::class)->decide($request, $response);

        return $response;
    }

    private function render(string $template): string
    {
        return self::getWiki()->services->get(TemplateEngine::class)->renderFromStringNoEscape($template, ['url' => self::address()]);
    }
}
