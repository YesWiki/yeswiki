<?php

namespace YesWiki\Test\Content\Service;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YesWiki\Content\Service\LegacyMarkupConverter;

require_once 'tests/YesWikiTestCase.php';

/** The converter rewrites every Doryphore page once, so each wakka rule is pinned here with no database. */
class LegacyMarkupConverterTest extends TestCase
{
    #[DataProvider('conversions')]
    public function testLegacyMarkupBecomesMarkdown(string $wakka, string $markdown): void
    {
        $this->assertSame($markdown, (new LegacyMarkupConverter())->convert($wakka));
    }

    /** @return array<string, array{string, string}> */
    public static function conversions(): array
    {
        return [
            'six equals is the top heading' => ['======Titre======', '# Titre'],
            'a table becomes a Markdown table headed by its first row' => ["[|\n|**Service**|**Solo**|\n|Backup|oui|\n|]", "| Service | Solo |\n| --- | --- |\n| Backup | oui |"],
            'a table with cell attributes stays an HTML table' => ["[|table-bordered\n|!class=\"total\"!**Total**|42|\n|]", "<table class=\"table-bordered\">\n<tr><td class=\"total\"><strong>Total</strong></td><td>42</td></tr>\n</table>"],
            'bold opened at a line end keeps its text' => ["\"\"<div>\"\"**\nPermettre aux collectifs.**\"\"</div>\"\"", "<div>\n\n**Permettre aux collectifs.**\n\n</div>"],
            'bold closing at a line end after raw html stays where it is' => ["un **\"\"<span>A</span>\"\"**\n**deux** trois", "un **<span>A</span>**\\\n**deux** trois"],
            'bold closed after raw closing tags closes before them' => ['""<div class="lead">""**Prenez contact"" </div>""**', "<div class=\"lead\">\n\n**Prenez contact**\n\n</div>"],
            'two equals is the smallest' => ['==Petit==', '##### Petit'],
            'a heading glued to text gets its own line' => ['avant ====Milieu==== après', "avant\n\n### Milieu\n\naprès"],
            'italic' => ['un //mot// penché', 'un *mot* penché'],
            'underline has no markdown, so html' => ['__souligné__', '<u>souligné</u>'],
            'strike' => ['@@barré@@', '~~barré~~'],
            'monospace' => ['##code##', '`code`'],
            'bold is the same' => ['**gras**', '**gras**'],
            'raw html loses its quotes' => ['""<span class="x">a</span>""', '<span class="x">a</span>'],
            'a block tag stands on its own paragraph' => ['""<div class="lead">""Texte""</div>""', "<div class=\"lead\">\n\nTexte\n\n</div>"],
            'an iframe stands on its own paragraph' => ['voir ""<iframe src="https://v.example/1"></iframe>"" ici', "voir\n\n<iframe src=\"https://v.example/1\"></iframe>\n\nici"],
            'a whole style element stands on its own paragraph' => ["\"\"<style>h3 {display:none;}</style>\"\"\nTexte", "<style>h3 {display:none;}</style>\n\nTexte"],
            'empty raw html leaves nothing' => ['""""', ''],
            'wiki link with a label' => ['[[PagePrincipale Accueil]]', '[Accueil](PagePrincipale)'],
            'wiki link without one' => ['[[PagePrincipale]]', '[PagePrincipale](PagePrincipale)'],
            'three dashes were a line break' => ['un---deux', 'un<br>deux'],
            'four or more are a rule, away from text' => ["texte\n----\nsuite", "texte\n\n----\n\nsuite"],
            'every newline was a break' => ["ligne un\nligne deux", "ligne un\\\nligne deux"],
            'indented list' => [" - un\n  - sous\n - deux", "- un\n  - sous\n- deux"],
            'ordered list' => [" 1) un\n 2) deux", "1. un\n1. deux"],
            'a list indented with tabs nests by tab' => ["\t- un\n\t\t- sous\n\t- deux", "- un\n  - sous\n- deux"],
            'a list mixing tabs and spaces keeps its levels' => ["\t- un\n\t  - sous\n    - deux\n \t- trois", "- un\n  - sous\n- deux\n  - trois"],
            'a wide first indent still starts at the top level' => ["      - un\n        - sous\n      - deux", "- un\n  - sous\n- deux"],
            'an item under a numbered item is indented past its number' => [" 1) un\n  - sous\n 2) deux", "1. un\n   - sous\n1. deux"],
            'three levels come back down to the first' => [" - a\n  - b\n   - c\n - d", "- a\n  - b\n    - c\n- d"],
            'text after a list does not join the last item' => [" - un\nfin", "- un\n\nfin"],
            'indentation without a marker is not code' => ['     texte décalé', 'texte décalé'],
            'code block' => ['%%(php)echo 1;%%', "```php\necho 1;\n```"],
            'a url keeps its slashes' => ['voir https://exemple.org//a//b', 'voir https://exemple.org//a//b'],
            'an action is left alone' => ['{{button text="//pas italique//" link="Page"}}', '{{button text="//pas italique//" link="Page"}}'],
            'a comment is left alone' => ['{# ======pas un titre====== #}', '{# ======pas un titre====== #}'],
            'an html block does not swallow the action under it' => [
                "\"\"<div data-tf-live=\"1\"></div><script src=\"x.js\"></script>\"\"\n{{end elem=\"section\"}}",
                "<div data-tf-live=\"1\"></div><script src=\"x.js\"></script>\n\n{{end elem=\"section\"}}",
            ],
            'a comment holding an action stands alone so it stays hidden' => [
                '{{end elem="section"}}{#""<center>""{{button text="x"}}""</center>""#}',
                "{{end elem=\"section\"}}\n\n{#\"\"<center>\"\"{{button text=\"x\"}}\"\"</center>\"\"#}",
            ],
            'a heading run over several lines keeps its first' => [
                "====Et voilà !\nsuite du texte====",
                "### Et voilà !\n\nsuite du texte",
            ],
            'italics across a list, item by item' => [
                "//- un\n- deux//",
                "- *un*\n- *deux*",
            ],
            'text after a block action moves to the next line' => [
                "{{section bgcolor=\"#2b6d4f\" class=\"cover\"}}**C'est :**\n - un\n{{end elem=\"section\"}}",
                "{{section bgcolor=\"#2b6d4f\" class=\"cover\"}}\n**C'est :**\n- un\n{{end elem=\"section\"}}",
            ],
            'text before a closing block action moves to the line above' => [
                "{{panel title=\"T\"}}\ncorps{{end elem=\"panel\"}}",
                "{{panel title=\"T\"}}\ncorps\n{{end elem=\"panel\"}}",
            ],
            'a block action on one line opens onto three' => [
                '{{section class="cover"}}x{{end elem="section"}}',
                "{{section class=\"cover\"}}\nx\n{{end elem=\"section\"}}",
            ],
            'block actions side by side each get a line' => [
                '{{end elem="col"}}{{col size="8"}}',
                "{{end elem=\"col\"}}\n{{col size=\"8\"}}",
            ],
            'blank lines in a row and trailing spaces are tidied' => ["un \n\n\n\ndeux", "un\n\ndeux"],
            'a label stays inline' => [
                '{{label}}texte{{end elem="label"}}',
                '{{label}}texte{{end elem="label"}}',
            ],
            'a block action inside a list item stays in the item' => [
                ' - {{section class="cover"}}{{button text="a" link="A"}}{{end elem="section"}}',
                '- {{section class="cover"}}{{button text="a" link="A"}}{{end elem="section"}}',
            ],
            'lines of actions get no break' => ["{{grid}}\n{{col size=\"6\"}}", "{{grid}}\n{{col size=\"6\"}}"],
            'a rule as a list item stays an item, the dropdown divider' => [
                "{{buttondropdown icon=\"cog\"}}\n - {{button text=\"a\" link=\"A\"}}\n - ------\n - {{button text=\"b\" link=\"B\"}}\n{{end elem=\"buttondropdown\"}}",
                "{{buttondropdown icon=\"cog\"}}\n- {{button text=\"a\" link=\"A\"}}\n- ***\n- {{button text=\"b\" link=\"B\"}}\n{{end elem=\"buttondropdown\"}}",
            ],
            'a nested divider keeps its level' => [" - un\n  - ----\n  - deux\n - trois", "- un\n  - ***\n  - deux\n- trois"],
            'a divider item next to bold' => [" - ----\n - **gras**", "- ***\n- **gras**"],
            'a style block keeps its lines' => [
                "\"\"<style>\n  .a {\n    color: red;\n  }\n</style>\"\"",
                "<style>\n  .a {\n    color: red;\n  }\n</style>",
            ],
            'a comment over several lines is left alone' => [
                "{# //x//\n - ------\n======T====== #}",
                "{# //x//\n - ------\n======T====== #}",
            ],
            'a bare stylesheet is not markup' => [
                "/* thème */\n.navbar {\n  background: red;\n  color: #fff\n}\n@media (max-width: 600px) {\n  .a,\n  .b:hover {\n    content: \"\";\n  }\n}\nh1 { font-size: 2em; }",
                "/* thème */\n.navbar {\n  background: red;\n  color: #fff\n}\n@media (max-width: 600px) {\n  .a,\n  .b:hover {\n    content: \"\";\n  }\n}\nh1 { font-size: 2em; }",
            ],
        ];
    }

    /** fairetilt.co's banner: a heading inside raw divs, which CommonMark only reads between blank lines. */
    public function testAHeadingInsideRawBlocksIsReadAsAHeading(): void
    {
        $wakka = '""<left>""""<div class="lead">""' . "\n" . '======Faire Tilt======""</div>""""</left>""';

        $this->assertSame(
            "<left>\n\n<div class=\"lead\">\n\n# Faire Tilt\n\n</div>\n\n</left>",
            (new LegacyMarkupConverter())->convert($wakka)
        );
    }

    #[DataProvider('conversions')]
    public function testConvertingTwiceChangesNothing(string $wakka, string $markdown): void
    {
        $converter = new LegacyMarkupConverter();
        $once = $converter->convert($wakka);

        $this->assertSame($markdown, $once);
        $this->assertSame($once, $converter->convert($once));
    }

    /** The divider must reach CommonMark as an item holding a rule, the shape postFormat() turns into a dropdown divider. */
    public function testTheDividerRendersAsAnItemHoldingARule(): void
    {
        $markdown = (new LegacyMarkupConverter())->convert(" - un\n - ------\n - deux");
        $html = (string)(new GithubFlavoredMarkdownConverter())->convert($markdown);

        $this->assertMatchesRegularExpression('/<ul>\s*<li>un<\/li>\s*<li>\s*<hr \/>\s*<\/li>\s*<li>deux<\/li>\s*<\/ul>/', $html);
    }

    #[DataProvider('prose')]
    public function testProseIsNeverTakenForAStylesheet(string $text): void
    {
        $this->assertFalse((new LegacyMarkupConverter())->isStylesheet($text));
    }

    /** @return array<string, array{string}> */
    public static function prose(): array
    {
        return [
            'lines with colons' => ["Bonjour\nNote: voir ci-dessous;\nfin"],
            'braces in a sentence' => ['Salut {toi}'],
            'css shown in a code block' => ["Le CSS :\n%%(css)\n.a {\n color: red;\n}\n%%"],
            'css in a raw style block' => ["\"\"<style>\n.a {\n color: red;\n}\n</style>\"\""],
            'a sentence ahead of rules' => ["Voici le style de la page, à copier\n.a {\n color: red;\n}"],
            'empty' => [''],
        ];
    }

    public function testRawHtmlKeepsWhatLooksLikeMarkup(): void
    {
        $this->assertSame('<b>//x// ---- y</b>', (new LegacyMarkupConverter())->convert('""<b>//x// ---- y</b>""'));
    }

    public function testAScriptKeepsItsLinesExactly(): void
    {
        $script = "<script>\n  var a = 1;\n  // commentaire\n</script>";

        $this->assertSame($script, (new LegacyMarkupConverter())->convert('""' . $script . '""'));
    }
}
