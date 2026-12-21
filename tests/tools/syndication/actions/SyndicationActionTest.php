<?php

namespace YesWiki\Test\Syndication\Action;

use SimplePie\Cache\BaseDataCache;
use SimplePie\Cache\File as FileCache;
use SimplePie\SimplePie;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';
require_once 'tools/syndication/vendor/autoload.php';

/**
 * The syndication action shows the HTML of a feed without anything that could run script.
 */
class SyndicationActionTest extends YesWikiTestCase
{
    private const URL = 'https://feed.example/syndication-action-test.xml';
    private const FEED = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0"><channel><title>Feed</title><link>https://feed.example/</link><description>Feed</description>
        <item><title>First item</title><link>https://feed.example/1?a=1</link><pubDate>Fri, 18 Dec 2026 10:00:00 +0000</pubDate>
        <description>&lt;p&gt;kept &lt;a href="https://example.com/"&gt;link&lt;/a&gt;&lt;/p&gt;&lt;svg onload="alert(1)"&gt;&lt;/svg&gt;&lt;details open ontoggle="alert(1)"&gt;x&lt;/details&gt;</description></item>
        <item><title>Second item</title><link>javascript:alert(1)</link><pubDate>Thu, 17 Dec 2026 10:00:00 +0000</pubDate><description>text</description></item>
        </channel></rss>
        XML;

    private FileCache $cache;

    protected function setUp(): void
    {
        $feed = new SimplePie();
        $feed->enable_cache(false);
        $feed->set_raw_data(self::FEED);
        $feed->init();
        $key = $feed->get_cache_filename(self::URL);
        $this->cache = new FileCache('./cache', $key, 'spc');
        $data = array_merge($feed->data, ['url' => self::URL, 'headers' => [], 'build' => \SimplePie\Misc::get_build()]);
        unset($data['cache_expiration_time']);
        (new BaseDataCache($this->cache))->set_data($key, $data, 3600);
    }

    protected function tearDown(): void
    {
        $this->cache->unlink();
    }

    public function testTheHtmlOfAFeedIsPurified()
    {
        foreach (['liste_description.twig', 'accordeon.twig', 'liste.twig'] as $template) {
            foreach (['', ' nbchar="5"'] as $option) {
                $html = $this->getWiki()->Format('{{syndication url="' . self::URL . '" template="' . $template . '"' . $option . '}}');

                $this->assertStringContainsString('First item', $html);
                $this->assertStringContainsString('Second item', $html);
                $this->assertStringContainsString('https://feed.example/1?a=1', $html);
                $this->assertStringNotContainsString('alert(1)', $html, $template);
            }
        }
    }

    public function testTheMarkupOfAFeedIsKept()
    {
        $html = $this->getWiki()->Format('{{syndication url="' . self::URL . '"}}');

        $this->assertStringContainsString('<p>kept <a href="https://example.com/">link</a></p>', $html);
    }
}
