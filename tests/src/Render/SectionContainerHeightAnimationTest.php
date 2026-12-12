<?php

namespace YesWiki\Test\Render;

use YesWiki\Render\Action\SectionAction;
use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A section without container, its height with a unit, and its animation as the rail writes it. */
class SectionContainerHeightAnimationTest extends YesWikiTestCase
{
    private function format(string $source): string
    {
        return $this->getWiki()->services->get(MarkdownFormatterService::class)->format($source);
    }

    public function testASectionWithoutContainerHoldsItsTextDirectly(): void
    {
        $html = $this->format("{{section nocontainer=\"1\"}}\n\nbord\n\n{{end elem=\"section\"}}");

        $this->assertMatchesRegularExpression('#<section[^>]*>\s*<p>bord</p>\s*</section>#', $html);
        $this->assertStringNotContainsString('yw-container', $html);
    }

    public function testNestedSectionsCloseWhatEachOneOpened(): void
    {
        $html = $this->format("{{section}}\n\nexterne\n\n{{section nocontainer=\"1\"}}\n\ninterne\n\n{{end elem=\"section\"}}\n\nsuite\n\n{{end elem=\"section\"}}");

        $this->assertSame(1, substr_count($html, 'class="yw-container"'));
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
        $this->assertMatchesRegularExpression('#<p>interne</p>\s*</section>.*<p>suite</p>\s*</div></section>#s', $html);
    }

    public function testTheHeightKeepsItsUnitAndABareNumberStaysInScreenHeight(): void
    {
        $this->assertSame('480px', SectionAction::minHeightCss('480px'));
        $this->assertSame('100svh', SectionAction::minHeightCss('100svh'));
        $this->assertSame('50vh', SectionAction::minHeightCss('50'));
        $this->assertSame('', SectionAction::minHeightCss('0px'));
        $this->assertSame('', SectionAction::minHeightCss('calc(1px)'));
        $this->assertStringContainsString('min-height:480px;', $this->format("{{section minheight=\"480px\"}}\n\nx\n\n{{end elem=\"section\"}}"));
    }

    public function testAnAnimationWrittenAmongTheClassesIsHeldUntilSeen(): void
    {
        $html = $this->format("{{section class=\"animate__animated animate__tada\"}}\n\nx\n\n{{end elem=\"section\"}}");

        $this->assertMatchesRegularExpression('#<section[^>]*class="[^"]*\byw-animate\b[^"]*"#', $html);
        $this->assertSame(1, substr_count($html, 'animate__tada'));
    }

    public function testAnEntranceNeedsNoStylesheetOfItsOwn(): void
    {
        $html = $this->format("{{section animation=\"yw-anim-up\"}}\n\nx\n\n{{end elem=\"section\"}}");

        $this->assertMatchesRegularExpression('#<section[^>]*class="[^"]*\byw-anim-up\b#', $html);
        $this->assertStringNotContainsString('yw-animate ', $html);
    }
}
