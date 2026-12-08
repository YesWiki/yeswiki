<?php

namespace YesWiki\Test\Kernel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use YesWiki\Kernel\Service\InstanceEntryPoints;

/** A farm wiki's index.php names its own folder, so a process that served another wiki before cannot lend it its own. */
#[CoversClass(InstanceEntryPoints::class)]
class InstanceEntryPointsTest extends TestCase
{
    private string $root;
    private string $program;
    private string $instance;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/yw-entry-points-' . bin2hex(random_bytes(4));
        $this->program = $this->root . '/program';
        $this->instance = $this->root . '/wiki';
        mkdir($this->program, 0o777, true);
        mkdir($this->instance, 0o777, true);
        file_put_contents($this->program . '/index.php', "<?php\necho YESWIKI_INSTANCE_DIR, '|', getenv('YESWIKI_INSTANCE_DIR');\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testTheIndexNamesItsOwnFolderOverAnInheritedOne(): void
    {
        $this->assertNull(InstanceEntryPoints::write($this->instance, $this->program));

        $script = sprintf("putenv('YESWIKI_INSTANCE_DIR=%s'); require %s;", $this->program, var_export($this->instance . '/index.php', true));
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script));

        $own = realpath($this->instance);
        $this->assertSame("{$own}|{$own}", $output, 'the folder another wiki left in the environment does not win');
    }

    public function testAnIndexWrittenBeforeTheFixIsRepaired(): void
    {
        $old = "<?php\n\ndefine('YESWIKI_PROGRAM_DIR', " . var_export($this->program, true) . ");\nputenv('YESWIKI_CONFIG_FILE=' . __DIR__ . '/yeswiki.config.php');\nrequire YESWIKI_PROGRAM_DIR . '/index.php';\n";
        file_put_contents($this->instance . '/index.php', $old);

        $this->assertTrue(InstanceEntryPoints::repair($this->instance));

        $script = sprintf("putenv('YESWIKI_INSTANCE_DIR=%s'); require %s;", $this->program, var_export($this->instance . '/index.php', true));
        $own = realpath($this->instance);
        $this->assertSame("{$own}|{$own}", shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)));
    }

    public function testRepairLeavesAFixedIndexAlone(): void
    {
        InstanceEntryPoints::write($this->instance, $this->program);
        $written = file_get_contents($this->instance . '/index.php');

        $this->assertFalse(InstanceEntryPoints::repair($this->instance));
        $this->assertSame($written, file_get_contents($this->instance . '/index.php'));
    }

    public function testRepairLeavesAnIndexThatStatesItsFolderAlone(): void
    {
        $binary = "<?php\n\ndefine('YESWIKI_PROGRAM_DIR', '/opt/program');\nputenv('YESWIKI_INSTANCE_DIR=' . __DIR__);\nputenv('YESWIKI_CONFIG_FILE=' . __DIR__ . '/yeswiki.config.php');\nrequire YESWIKI_PROGRAM_DIR . '/index.php';\n";
        file_put_contents($this->instance . '/index.php', $binary);

        $this->assertFalse(InstanceEntryPoints::repair($this->instance));
        $this->assertSame($binary, file_get_contents($this->instance . '/index.php'));
    }

    public function testRepairLeavesAProgramsOwnIndexAlone(): void
    {
        $this->assertFalse(InstanceEntryPoints::repair($this->program));
        $this->assertStringNotContainsString('YESWIKI_PROGRAM_DIR', (string)file_get_contents($this->program . '/index.php'));
    }
}
