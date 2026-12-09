<?php

namespace YesWiki\Test;

use PHPUnit\Framework\TestCase;
use YesWiki\Core\ComposerScriptsHelper;

/** The upstream fixes applied to vendor/ after an install land once, survive a second run, and leave code they no longer match alone. */
class ComposerScriptsHelperTest extends TestCase
{
    private const PRISTINE_IRI = 'tests/fixtures/simplepie/IRI-1.9.0.php.txt';

    private string $vendorDir;

    protected function setUp(): void
    {
        $this->vendorDir = sys_get_temp_dir() . '/yeswiki-backport-' . bin2hex(random_bytes(4));
        mkdir($this->vendorDir . '/simplepie/simplepie/src', 0o775, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->iriPath());
        @rmdir($this->vendorDir . '/simplepie/simplepie/src');
        @rmdir($this->vendorDir . '/simplepie/simplepie');
        @rmdir($this->vendorDir . '/simplepie');
        @rmdir($this->vendorDir);
    }

    public function testSimplePie190GetsTheNullSchemeGuardsOnceAndOnlyOnce(): void
    {
        copy(self::PRISTINE_IRI, $this->iriPath());

        $this->backport();
        $patched = (string)file_get_contents($this->iriPath());
        $this->backport();

        $this->assertStringContainsString('isset($this->scheme, $this->normalization[$this->scheme][$name])', $patched);
        $this->assertStringContainsString("scheme_normalization()\n    {\n        if (\$this->scheme === null) {\n            return;", $patched);
        $this->assertStringContainsString('} elseif ($this->scheme !== null && !empty($this->normalization[$this->scheme][\'ipath\'])', $patched);
        $this->assertSame($patched, file_get_contents($this->iriPath()));
    }

    public function testCodeTheBackportNoLongerMatchesIsLeftAsItIs(): void
    {
        file_put_contents($this->iriPath(), "<?php\n\nclass IRI {}\n");

        $output = $this->backport();

        $this->assertSame("<?php\n\nclass IRI {}\n", file_get_contents($this->iriPath()));
        $this->assertStringContainsString('drop this backport', $output);
    }

    public function testTheInstalledSimplePieResolvesARelativeLinkWithoutADeprecation(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_DEPRECATED);
        try {
            $resolved = \SimplePie\IRI::absolutize('https://example.org/feed/', 'item/1');
            new \SimplePie\IRI('relative/path');
        } finally {
            restore_error_handler();
        }

        $this->assertSame('https://example.org/feed/item/1', $resolved instanceof \SimplePie\IRI ? $resolved->get_iri() : null);
        $this->assertSame([], $deprecations);
    }

    private function iriPath(): string
    {
        return $this->vendorDir . '/simplepie/simplepie/src/IRI.php';
    }

    private function backport(): string
    {
        ob_start();
        ComposerScriptsHelper::backportVendorFixes($this->vendorDir);

        return (string)ob_get_clean();
    }
}
