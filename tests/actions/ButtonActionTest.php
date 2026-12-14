<?php

namespace YesWiki\Test\Core\Action;

use YesWiki\Test\Core\YesWikiTestCase;
use YesWiki\Wiki;

require_once 'tests/YesWikiTestCase.php';

/** The link written by the button action. */
class ButtonActionTest extends YesWikiTestCase
{
    public function testAScriptLinkIsRefused()
    {
        foreach (['javascript:alert(1)', 'JavaScript:alert(1)', ' java script:alert(1)', 'javascript&colon;alert(1)', 'data:text/html,x', 'vbscript:x'] as $link) {
            $html = $this->getWiki()->Format('{{button link="' . $link . '" text="Programme"}}');
            preg_match_all('/href="([^"]*)"/', $html, $hrefs);
            foreach ($hrefs[1] as $href) {
                $this->assertFalse(Wiki::isScriptUrl($href), $html);
            }
        }
    }

    public function testAnOrdinaryLinkIsKept()
    {
        $html = $this->getWiki()->Format('{{button link="https://example.org/?a=1&b=2" text="Programme"}}');

        $this->assertStringContainsString('href="https://example.org/?a=1&amp;b=2"', $html);
    }

    public function testTheClassCannotOpenAnAttribute()
    {
        $html = $this->getWiki()->Format("{{button link=\"https://example.org\" class='x\" onmouseover=\"alert(1)' text=\"Programme\"}}");

        $this->assertStringNotContainsString('" onmouseover="', $html);
    }
}
