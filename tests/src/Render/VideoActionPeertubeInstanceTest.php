<?php

namespace YesWiki\Test\Render;

use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The PeerTube instance the video action embeds. */
class VideoActionPeertubeInstanceTest extends YesWikiTestCase
{
    /** @return list<string> */
    private function iframeSources(string $source): array
    {
        $html = $this->getWiki()->services->get(MarkdownFormatterService::class)->format($source);
        preg_match_all('/<iframe[^>]*\ssrc="([^"]*)"/', $html, $sources);
        $this->assertNotEmpty($sources[1], $html);

        return array_map(static fn (string $src): string => html_entity_decode($src, ENT_QUOTES | ENT_HTML5), $sources[1]);
    }

    public function testAnInstanceThatIsNotAWebAddressIsReplacedByTheDefault(): void
    {
        foreach (['javascript:alert(1)//', 'JavaScript:alert(1)//', 'data:text/html,x', '//evil.example', 'https://', "java\tscript:alert(1)//"] as $instance) {
            foreach ($this->iframeSources('{{video server="peertube" id="abc" peertubeinstance="' . $instance . '"}}') as $src) {
                $this->assertMatchesRegularExpression('`^https?://[^/]+/videos/embed/abc$`', $src, $instance);
                $this->assertStringNotContainsString('evil.example', $src);
            }
        }
    }

    public function testAWebAddressIsKept(): void
    {
        $this->assertSame(
            ['https://tube.example.org/videos/embed/abc'],
            $this->iframeSources('{{video server="peertube" id="abc" peertubeinstance="https://tube.example.org"}}')
        );
    }
}
