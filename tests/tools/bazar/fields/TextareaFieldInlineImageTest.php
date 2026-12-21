<?php

namespace YesWiki\Test\Bazar\Field;

use YesWiki\Bazar\Field\TextareaField;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** An image pasted in an html textarea is stored as a file that runs no script. */
class TextareaFieldInlineImageTest extends YesWikiTestCase
{
    private const ENTRY_TAG = 'TextareaFieldInlineImageEntry';

    protected function tearDown(): void
    {
        array_map('unlink', $this->stored());
    }

    private function stored(): array
    {
        return array_merge(glob('files/' . self::ENTRY_TAG . '_*') ?: [], glob('files/' . self::ENTRY_TAG . '/*') ?: []);
    }

    private function saveImage(string $type, string $content): string
    {
        $wiki = $this->getWiki();
        $GLOBALS['wiki'] = $wiki;
        $field = new TextareaField(array_replace(array_fill(0, 20, ''), [0 => 'textelong', 1 => 'bf_projet', 7 => 'html']), $wiki->services);
        $field->formatValuesBeforeSave([
            'id_fiche' => self::ENTRY_TAG,
            'bf_projet' => '<p>a</p><img src="data:image/' . $type . ';base64,' . base64_encode($content) . '">',
        ]);
        $stored = $this->stored();
        $this->assertCount(1, $stored);

        return file_get_contents($stored[0]);
    }

    public function testAnSvgIsStoredWithoutItsScripts()
    {
        $svg = $this->saveImage('svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script><rect width="10" height="10"/></svg>');

        $this->assertStringContainsString('<rect', $svg);
        $this->assertStringNotContainsString('onload', $svg);
        $this->assertStringNotContainsString('<script', $svg);
    }

    public function testAnotherImageIsStoredAsSent()
    {
        $this->assertSame("\x89PNG bytes", $this->saveImage('png', "\x89PNG bytes"));
    }
}
