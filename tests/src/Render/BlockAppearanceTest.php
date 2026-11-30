<?php

/** The brush writes how a block looks as classes on the `{...}` line above it, next to its width. */

namespace YesWiki\Test\Render;

use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

class BlockAppearanceTest extends YesWikiTestCase
{
    private function render(string $wikiSource): string
    {
        return $this->getWiki()->services->get(MarkdownFormatterService::class)->format($wikiSource);
    }

    public function testATextBlockTakesItsWidthAndItsLook(): void
    {
        $html = $this->render("{.yw-col-6 .yw-mt-3 .yw-bg-primary .yw-bg-30 .yw-text-center}\nTexte");

        $this->assertStringContainsString('<p class="yw-col-6 yw-mt-3 yw-bg-primary yw-bg-30 yw-text-center">Texte</p>', $html);
    }

    public function testAColumnTakesTheLookWrittenAboveIt(): void
    {
        $html = $this->render("{{grid}}\n{.yw-bg-warning .yw-pt-2}\n{{col size=\"6\"}}\nTexte\n{{end elem=\"col\"}}\n{{end elem=\"grid\"}}");

        $this->assertMatchesRegularExpression('/<div class="[^"]*yw-col[^"]*yw-bg-warning yw-pt-2"/', $html);
        $this->assertSame(substr_count($html, '<div'), substr_count($html, '</div>'));
    }
}
