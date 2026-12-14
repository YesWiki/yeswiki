<?php

namespace YesWiki\Test\Render;

use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The link written by the button action. */
class ButtonActionLinkTest extends YesWikiTestCase
{
    private function render(string $source): string
    {
        return $this->getWiki()->services->get(MarkdownFormatterService::class)->format($source);
    }

    public function testAScriptLinkIsRefused(): void
    {
        foreach (['javascript:alert(1)', 'JavaScript:alert(1)', 'javascript&colon;alert(1)', 'data:text/html,x', 'vbscript:x'] as $link) {
            $html = $this->render('{{button link="' . $link . '" text="Programme"}}');
            preg_match_all('/href="([^"]*)"/', $html, $hrefs);
            foreach ($hrefs[1] as $href) {
                $this->assertFalse(UrlFormatter::isScriptUrl($href), $html);
            }
        }
    }

    public function testAnOrdinaryLinkIsKept(): void
    {
        $this->assertStringContainsString('href="https://example.org/"', $this->render('{{button link="https://example.org/" text="Programme"}}'));
    }
}
