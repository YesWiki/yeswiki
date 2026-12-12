<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\TestCase;
use YesWiki\Content\Service\PositioningRewriter;

/** Alignment and float classes leave the component tags for the block's `{...}` line. */
class PositioningRewriterTest extends TestCase
{
    private function rewrite(string $text, int &$inline = 0): string
    {
        return (new PositioningRewriter())->rewriteText($text, $inline);
    }

    public function testACentredImageAloneOnItsLineGetsAnAlignmentLine(): void
    {
        $this->assertSame(
            "Avant\n\n{.yw-text-center}\n{{attach file=\"a.jpg\" class=\"whiteborder\"}}\n\nAprès",
            $this->rewrite("Avant\n\n{{attach file=\"a.jpg\" class=\"center whiteborder\"}}\n\nAprès")
        );
    }

    public function testAFloatToTheLeftIsSimplyDropped(): void
    {
        $this->assertSame('{{attach file="a.jpg"}}', $this->rewrite('{{attach file="a.jpg" class="left"}}'));
    }

    public function testTheAlignmentJoinsAnExistingLineWithoutOverridingIt(): void
    {
        $this->assertSame(
            "{.yw-col-6 .yw-text-right}\n{{button link=\"P\" text=\"Go\"}}",
            $this->rewrite("{.yw-col-6}\n{{button link=\"P\" text=\"Go\" class=\"pull-right\"}}")
        );
        $this->assertSame(
            "{.yw-text-left}\n{{video id=\"x\"}}",
            $this->rewrite("{.yw-text-left}\n{{video id=\"x\" class=\"pull-right\"}}")
        );
    }

    public function testALightShadowBecomesTheGenericShadow(): void
    {
        $this->assertSame(
            "{.yw-text-right .yw-shadow-sm}\n{{attach file=\"a.jpg\"}}",
            $this->rewrite('{{attach file="a.jpg" class="right lightshadow"}}')
        );
    }

    public function testASectionAlignmentGoesAboveTheSection(): void
    {
        $this->assertSame(
            "{.yw-text-center}\n{{section bgcolor=\"red\" class=\"full-width\"}}\n\nx\n\n{{end elem=\"section\"}}",
            $this->rewrite("{{section bgcolor=\"red\" class=\"text-center full-width\"}}\n\nx\n\n{{end elem=\"section\"}}")
        );
    }

    public function testATagInsideAParagraphLosesItsPlacementAndIsCounted(): void
    {
        $inline = 0;
        $this->assertSame(
            'Texte {{button link="P" text="Go"}} suite',
            $this->rewrite('Texte {{button link="P" text="Go" class="pull-right"}} suite', $inline)
        );
        $this->assertSame(1, $inline);

        $inline = 0;
        $this->assertSame(
            "Une ligne\n{{attach file=\"a.jpg\"}}",
            $this->rewrite("Une ligne\n{{attach file=\"a.jpg\" class=\"center\"}}", $inline)
        );
        $this->assertSame(1, $inline);
    }

    public function testOtherActionsAndProseAreLeftAlone(): void
    {
        $text = "Le mot center et {{grid class=\"center\"}}\n{{attach file=\"a.jpg\" class=\"zoom\"}}";
        $this->assertSame($text, $this->rewrite($text));
    }

    public function testRunningItTwiceChangesNothingMore(): void
    {
        $once = $this->rewrite("{{attach file=\"a.jpg\" class=\"right lightshadow\"}}\n\n{{button class=\"pull-right\"}}");
        $this->assertSame($once, $this->rewrite($once));
    }

    public function testTheRuntimeDropsPlacementAndKeepsTheRest(): void
    {
        $this->assertSame('attached_file zoom yw-shadow-sm', PositioningRewriter::withoutPositioning('attach', 'attached_file left zoom lightshadow'));
        $this->assertSame('btn-block', PositioningRewriter::withoutPositioning('button', 'pull-right btn-block'));
    }
}
