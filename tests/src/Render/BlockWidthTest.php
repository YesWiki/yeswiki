<?php

/** A `{.yw-col-N}` line above a block sizes it, whether the block is text or a component. */

namespace YesWiki\Test\Render;

use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

class BlockWidthTest extends YesWikiTestCase
{
    private function render(string $wikiSource): string
    {
        return $this->getWiki()->services->get(MarkdownFormatterService::class)->format($wikiSource);
    }

    public function testATextBlockTakesItsWidthAsAClass(): void
    {
        $html = $this->render("{.yw-col-6}\nGauche\n\n{.yw-col-6}\n## Droite");

        $this->assertStringContainsString('<p class="yw-col-6">Gauche</p>', $html);
        $this->assertMatchesRegularExpression('/<h2 [^>]*class="yw-col-6"/', $html);
    }

    public function testAComponentIsWrappedInABlockOfThatWidth(): void
    {
        $html = $this->render("{.yw-col-4}\n{{button link=\"https://example.test\" text=\"Écrire\"}}");

        $this->assertMatchesRegularExpression('/^<div class="yw-col-4"><a [^>]*>[^<]*crire<\/a><\/div>$/', trim($html));
    }

    public function testAWrapperTakesItsWidthOnItsOwnOpeningElement(): void
    {
        $html = $this->render("{.yw-col-8}\n{{section}}\nDedans\n{{end elem=\"section\"}}");

        $this->assertMatchesRegularExpression('/<section class="[^"]*yw-col-8[^"]*"/', $html);
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'), 'no wrapper div added around a half-open element');
    }

    public function testAComponentWithoutAWidthIsLeftAsItWas(): void
    {
        $html = $this->render('{{button link="https://example.test" text="Écrire"}}');

        $this->assertStringNotContainsString('yw-col-', $html);
    }

    public function testOnlyTheClassAndIdAttributesReachAComponent(): void
    {
        $html = $this->render("{.yw-col-6 #ici onclick=\"alert(1)\"}\n{{button link=\"https://example.test\" text=\"Écrire\"}}");

        $this->assertStringContainsString('<div class="yw-col-6" id="ici">', $html);
        $this->assertStringNotContainsString('onclick', $html);
    }

    public function testAWidthLeftAboveAClosingTagIsDropped(): void
    {
        $html = $this->render("{{grid}}\n{{col size=\"6\"}}\nTexte\n\n{.yw-col-6}\n{{end elem=\"col\"}}\n{{end elem=\"grid\"}}");

        $this->assertStringNotContainsString('yw-col-6', $html);
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
    }
}
