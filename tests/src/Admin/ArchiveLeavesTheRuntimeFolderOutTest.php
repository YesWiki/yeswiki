<?php

namespace YesWiki\Test\Admin;

use YesWiki\Admin\Service\ArchiveService;
use YesWiki\Files\Service\Storage;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** No backup carries the runtime folder, so zipping a live SQLite index never drops this process's locks on it. */
class ArchiveLeavesTheRuntimeFolderOutTest extends YesWikiTestCase
{
    private string $index = '';
    private string $root = '';
    private string $zipPath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->getWiki();
        $this->index = Storage::RUNTIME_FOLDER . '/yw-archive-test-' . bin2hex(random_bytes(4));
        @mkdir(\YESWIKI_INSTANCE_DIR . '/' . $this->index, 0o755, true);
        $this->zipPath = sys_get_temp_dir() . '/yw-search-index-archive-' . bin2hex(random_bytes(4)) . '.zip';
        $this->root = sys_get_temp_dir() . '/yw-search-index-restore-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg(\YESWIKI_INSTANCE_DIR . '/' . $this->index) . ' ' . escapeshellarg($this->zipPath) . ' ' . escapeshellarg($this->root));
        parent::tearDown();
    }

    /** @return list<string> */
    private function archivePrivate(): array
    {
        $archives = $this->getWiki()->services->get(ArchiveService::class);
        $output = '';
        $created = (new \ReflectionMethod($archives, 'createZip'))->invokeArgs($archives, [$this->zipPath, [], [], &$output, '', false, null, '', ['private']]);
        $this->assertTrue($created, $output);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($this->zipPath));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string)$zip->getNameIndex($i);
        }
        $zip->close();

        return $names;
    }

    public function testNothingOfTheRuntimeFolderIsArchived(): void
    {
        file_put_contents(\YESWIKI_INSTANCE_DIR . '/' . $this->index . '/index.db', 'an index');

        $names = $this->archivePrivate();

        $this->assertContains('private/.htaccess', $names, 'the rest of private/ is archived');
        $this->assertSame([], array_values(array_filter($names, fn (string $name) => str_starts_with($name, Storage::RUNTIME_FOLDER))));
    }

    private function read(\PDO $connection): mixed
    {
        $statement = $connection->query('SELECT v FROM t');
        $this->assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    public function testAnOpenIndexKeepsItsWalThroughABackup(): void
    {
        $database = \YESWIKI_INSTANCE_DIR . '/' . $this->index . '/index.db';
        $held = new \PDO('sqlite:' . $database);
        $held->exec('PRAGMA journal_mode=WAL; CREATE TABLE t (v TEXT); INSERT INTO t VALUES (\'kept\');');
        $this->assertSame('kept', $this->read($held));
        $this->assertFileExists("$database-wal");

        $this->archivePrivate();
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('$p = new PDO("sqlite:" . $argv[1]); $p->query("SELECT count(*) FROM t")->fetchColumn(); $p = null;') . ' ' . escapeshellarg($database), $out, $status);
        $this->assertSame(0, $status);

        $this->assertFileExists("$database-wal", 'the other process took itself for the last connection: this one lost its locks');
        $this->assertSame('kept', $this->read($held));
    }

    public function testARestoreLeavesTheRuntimeFolderAlone(): void
    {
        foreach ([Storage::RUNTIME_FOLDER . '/fulltextsearch/contents/loupe.db' => 'live index', 'private/added-since.txt' => 'gone'] as $path => $content) {
            @mkdir(\dirname($this->root . '/' . $path), 0o755, true);
            file_put_contents($this->root . '/' . $path, $content);
        }
        $zip = new \ZipArchive();
        $zip->open($this->zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addEmptyDir('private');
        $zip->addFromString('private/kept.txt', 'kept');
        $zip->close();

        $zip->open($this->zipPath);
        try {
            $this->getWiki()->services->get(ArchiveService::class)->removeFilesAbsentFromArchive($zip, $this->root);
        } finally {
            $zip->close();
        }

        $this->assertFileDoesNotExist($this->root . '/private/added-since.txt');
        $this->assertFileExists($this->root . '/' . Storage::RUNTIME_FOLDER . '/fulltextsearch/contents/loupe.db');
    }

    public function testRuntimeDataInABackupIsNotRestored(): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addEmptyDir($this->index);
        $zip->addFromString($this->index . '/index.db', 'a copy taken while it was written');
        $zip->close();

        $zip->open($this->zipPath);
        try {
            (new \ReflectionMethod(ArchiveService::class, 'restoreFilesFromZip'))
                ->invoke($this->getWiki()->services->get(ArchiveService::class), $zip);
        } finally {
            $zip->close();
        }

        $this->assertFileDoesNotExist(\YESWIKI_INSTANCE_DIR . '/' . $this->index . '/index.db');
    }
}
