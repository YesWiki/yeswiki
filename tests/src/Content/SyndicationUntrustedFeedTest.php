<?php

namespace YesWiki\Test\Content;

use YesWiki\Render\Service\Performer;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The HTML of a feed is shown without anything that could run script, in every template and Presentation. */
class SyndicationUntrustedFeedTest extends YesWikiTestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'yw-feed') . '.xml';
        file_put_contents($this->file, <<<'XML'
            <?xml version="1.0" encoding="utf-8"?>
            <rss version="2.0"><channel><title>Feed</title><link>https://feed.example/</link><description>Feed</description>
            <item><title>First item</title><link>https://feed.example/1?a=1</link><pubDate>Fri, 18 Dec 2026 10:00:00 +0000</pubDate>
            <description>&lt;p&gt;kept &lt;a href="https://example.com/"&gt;link&lt;/a&gt;&lt;/p&gt;&lt;svg onload="alert(1)"&gt;&lt;/svg&gt;&lt;details open ontoggle="alert(1)"&gt;x&lt;/details&gt;</description></item>
            <item><title>Second item</title><link>javascript:alert(1)</link><pubDate>Thu, 17 Dec 2026 10:00:00 +0000</pubDate><description>text</description></item>
            </channel></rss>
            XML);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function show(string $template, string $maxchars = ''): string
    {
        return (string)$this->getWiki()->services->get(Performer::class)->run('syndication', 'action', [
            'url' => $this->file,
            'template' => $template,
            'maxchars' => $maxchars,
        ]);
    }

    public function testNoScriptIsLeft(): void
    {
        foreach (['liste_description.twig', 'accordeon.twig', 'liste.twig', 'card', 'list', 'timeline'] as $template) {
            foreach (['', '5'] as $maxchars) {
                $html = $this->show($template, $maxchars);

                $this->assertStringContainsString('First item', $html, $template);
                $this->assertStringContainsString('Second item', $html, $template);
                $this->assertStringNotContainsString('alert(1)', $html, $template);
            }
        }
    }

    public function testOrdinaryMarkupIsKept(): void
    {
        $html = $this->show('liste_description.twig');

        $this->assertStringContainsString('<p>kept <a href="https://example.com/">link</a></p>', $html);
        $this->assertStringContainsString('href="https://feed.example/1?a=1"', $html);
    }
}
