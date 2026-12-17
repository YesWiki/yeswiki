<?php

namespace YesWiki\Test\Attach\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use YesWiki\Attach\Service\UploadFolderProtection;

require_once 'includes/autoload.inc.php';
require_once 'tools/attach/services/UploadFolderProtection.php';

class UploadFolderProtectionTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/yeswiki-uploads-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        @unlink($this->folder . '/.htaccess');
        @rmdir($this->folder);
    }

    private function install(): string
    {
        (new UploadFolderProtection(new ParameterBag(['attach_config' => ['upload_path' => $this->folder]])))->install();

        return file_get_contents($this->folder . '/.htaccess');
    }

    public function testTheRulesAreWrittenOnceEvenWhenTheFolderIsMissing()
    {
        $this->assertSame(UploadFolderProtection::RULES, $this->install());
        $this->assertSame(UploadFolderProtection::RULES, $this->install());
    }

    public function testTheRulesOfTheWebmasterAreKept()
    {
        mkdir($this->folder);
        file_put_contents($this->folder . '/.htaccess', "Options -Indexes\n");

        $content = $this->install();

        $this->assertStringStartsWith("Options -Indexes\n", $content);
        $this->assertStringEndsWith(UploadFolderProtection::RULES, $content);
        $this->assertSame($content, $this->install());
    }
}
