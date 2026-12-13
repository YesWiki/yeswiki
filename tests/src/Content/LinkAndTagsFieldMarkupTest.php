<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Field\BazarField;
use YesWiki\Content\Field\LinkField;
use YesWiki\Content\Field\TagsField;
use YesWiki\Content\Service\FieldFactory;
use YesWiki\Content\Service\PageManager;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Search\Service\SearchIndexer;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** URL and tags field values never reach a page as markup, whether stored before or after cleaning. */
class LinkAndTagsFieldMarkupTest extends YesWikiTestCase
{
    private const PAGE_TAG = 'LinkAndTagsFieldMarkupPage';
    private const PAYLOAD = '<img src=x onerror=alert(1)>';

    private YesWikiRuntime $wiki;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $GLOBALS['yeswikiServices'] = $this->wiki->services;
    }

    protected function tearDown(): void
    {
        $this->wiki->services->get(SearchIndexer::class)->delete(self::PAGE_TAG);
        $this->wiki->services->get(PageManager::class)->deleteOrphaned(self::PAGE_TAG);
    }

    /** @return array<string, array{string, ?string}> */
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
    public function testAUrlIsCleanedOnSave(string $value, ?string $expected): void
    {
        $this->assertSame($expected, LinkField::cleanUrl($value));
    }

    public function testTagsLoseTheirMarkupOnSave(): void
    {
        $this->assertSame(
            ['gardening', 'alert(1)', "l'eau"],
            TagsField::cleanTags('gardening, ' . self::PAYLOAD . ",</script><script>alert(1)</script>,,l'eau")
        );
    }

    /** @param array<int, string> $set */
    private function field(string $type, string $name, array $set = []): BazarField
    {
        $values = array_fill(0, 16, '');
        $values[0] = $type;
        $values[1] = $name;
        $values[2] = 'Label';
        foreach ($set as $index => $value) {
            $values[$index] = $value;
        }
        $field = $this->wiki->services->get(FieldFactory::class)->create($values);
        $this->assertInstanceOf(BazarField::class, $field);

        return $field;
    }

    public function testATagOfferedAsAFacetIsText(): void
    {
        $this->wiki->services->get(PageManager::class)->save(
            self::PAGE_TAG,
            [PageBody::CONTENT => 'tagged', PageBody::KEYWORDS => [self::PAYLOAD, "l'eau"]],
            '',
            true
        );
        $this->wiki->services->get(SearchIndexer::class)->index(self::PAGE_TAG);

        $field = $this->field('tags', 'bf_tags');
        $this->assertInstanceOf(TagsField::class, $field);
        $options = $field->getOptions();

        $this->assertSame('&lt;img src=x onerror=alert(1)&gt;', $options[self::PAYLOAD]);
        $this->assertSame("l'eau", $options["l'eau"]);
    }

    public function testAStoredVideoLinkIsPrintedAsText(): void
    {
        $html = $this->field('lien_internet', 'bf_url', [3 => 'displayvideo'])
            ->renderStaticIfPermitted(['bf_url' => 'https://vimeo.com/1"><img src=x onerror=alert(1)>']);

        $this->assertStringNotContainsString('<img', $html);
    }

    public function testAVideoLinkStillShowsTheVideo(): void
    {
        $html = $this->field('lien_internet', 'bf_url', [3 => 'displayvideo'])
            ->renderStaticIfPermitted(['bf_url' => 'https://vimeo.com/76979871']);

        $this->assertStringContainsString('<a href="https://vimeo.com/76979871" class="newtab">https://vimeo.com/76979871</a>', $html);
    }

    public function testAStoredJavascriptLinkIsNotALink(): void
    {
        $html = $this->field('lien_internet', 'bf_url')->renderStaticIfPermitted(['bf_url' => 'javascript:alert(1)']);

        $this->assertStringNotContainsString('href="javascript', $html);
    }
}
