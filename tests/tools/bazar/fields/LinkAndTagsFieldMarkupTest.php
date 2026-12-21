<?php

namespace YesWiki\Test\Bazar\Field;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Bazar\Field\LinkField;
use YesWiki\Bazar\Field\TagsField;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Core\Service\TripleStore;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * URL and tags field values never reach a page as markup, whether stored before or after cleaning.
 */
class LinkAndTagsFieldMarkupTest extends YesWikiTestCase
{
    private const PAYLOAD = '<img src=x onerror=alert(1)>';

    private $wiki;
    private ?string $formId = null;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
    }

    protected function tearDown(): void
    {
        $this->wiki->services->get(TripleStore::class)->delete('LinkAndTagsFieldMarkupTest', 'http://outils-reseaux.org/_vocabulary/tag', null, '', '');
        if ($this->formId !== null) {
            $this->wiki->services->get(FormManager::class)->delete($this->formId);
        }
    }

    public static function urls(): array
    {
        return [
            'quote breaking out of the attribute' => ['https://vimeo.com/1"><img src=x onerror=alert(1)>', 'https://vimeo.com/1%22%3E%3Cimg%20src=x%20onerror=alert(1)%3E'],
            'markup in the path' => ['https://example.org/<b>', 'https://example.org/%3Cb%3E'],
            'javascript scheme' => ['javascript:alert(1)', null],
            'mailto scheme' => ['mailto:a@b.c', null],
            'default placeholder' => ['https://', null],
            'empty' => ['  ', null],
            'no scheme' => ['www.example.org', 'https://www.example.org'],
            'no scheme with a port' => ['example.org:8080/x', 'https://example.org:8080/x'],
            'query string kept' => ['https://youtube.com/watch?v=a&t=3', 'https://youtube.com/watch?v=a&t=3'],
        ];
    }

    #[DataProvider('urls')]
    public function testAUrlIsCleanedOnSave(string $value, ?string $expected)
    {
        $this->assertSame($expected, LinkField::cleanUrl($value));
    }

    public function testTagsLoseTheirMarkupOnSave()
    {
        $this->assertSame(
            ['gardening', 'alert(1)', 'a&b'],
            TagsField::cleanTags('gardening, ' . self::PAYLOAD . ',</script><script>alert(1)</script>,,a&b')
        );
    }

    private function field(string $line)
    {
        $this->formId = $this->wiki->services->get(FormManager::class)->create([
            'bn_label_nature' => 'Link and tags markup test form',
            'bn_template' => $line,
            'bn_condition' => '',
        ]);

        return $this->wiki->services->get(FormManager::class)->getOne($this->formId)['prepared'][0];
    }

    public function testAStoredTagIsPrintedAsText()
    {
        $field = $this->field('tags***bf_tags***Mots clés*** *** *** *** *** ***0*** *** *** * *** * *** *** *** ***');

        $html = $field->renderStaticIfPermitted(['id_fiche' => 'X', 'bf_tags' => 'ok,' . self::PAYLOAD]);

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function testATagOfferedAsAFacetIsText()
    {
        $this->wiki->services->get(TripleStore::class)->create('LinkAndTagsFieldMarkupTest', 'http://outils-reseaux.org/_vocabulary/tag', self::PAYLOAD, '', '');
        $field = $this->field('tags***bf_tags***Mots clés*** *** *** *** *** ***0*** *** *** * *** * *** *** *** ***');

        $this->assertSame('&lt;img src=x onerror=alert(1)&gt;', $field->getOptions()[self::PAYLOAD]);
    }

    public function testAStoredVideoLinkIsPrintedAsText()
    {
        $field = $this->field('lien_internet***bf_url***Site***displayvideo*** *** *** *** ***0*** *** *** * *** * *** *** *** ***');

        $html = $field->renderStaticIfPermitted(['id_fiche' => 'X', 'bf_url' => 'https://vimeo.com/1"><img src=x onerror=alert(1)>']);

        $this->assertStringNotContainsString('<img', $html);
    }

    public function testAVideoLinkStillShowsTheVideo()
    {
        $field = $this->field('lien_internet***bf_url***Site***displayvideo*** *** *** *** ***0*** *** *** * *** * *** *** *** ***');

        $html = $field->renderStaticIfPermitted(['id_fiche' => 'X', 'bf_url' => 'https://vimeo.com/76979871']);

        $this->assertStringContainsString('<a href="https://vimeo.com/76979871" class="newtab">https://vimeo.com/76979871</a>', $html);
    }

    public function testAStoredJavascriptLinkIsNotALink()
    {
        $field = $this->field('lien_internet***bf_url***Site*** *** *** *** *** ***0*** *** *** * *** * *** *** *** ***');

        $html = $field->renderStaticIfPermitted(['id_fiche' => 'X', 'bf_url' => 'javascript:alert(1)']);

        $this->assertStringNotContainsString('href="javascript', $html);
    }
}
