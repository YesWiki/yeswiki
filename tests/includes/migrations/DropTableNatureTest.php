<?php

namespace YesWiki\Test\Core\Migration;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Core\Service\DbService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';
require_once 'includes/migrations/20261210000000_DropTableNature.php';

/**
 * The `nature` table goes once its forms are all in pages, and stays when one is not; works on a copy of the table.
 */
class DropTableNatureTest extends YesWikiTestCase
{
    private const TEMPLATE = "texte***bf_titre***Título ça'\\s***255***255*** *** ***text***1*** *** *** *** *** *** ***\n"
        . 'checkbox***ListeType***Type*** *** *** ***bf_type*** ***0*** *** *** * *** * *** *** *** ***asc***';

    private DbService $db;
    private FormManager $forms;
    private string $table;
    private string $folder;
    private string $id;

    protected function setUp(): void
    {
        $wiki = $GLOBALS['wiki'] = $this->getWiki();
        $this->db = $wiki->services->get(DbService::class);
        $this->forms = $wiki->services->get(FormManager::class);
        $this->table = trim($this->db->prefixTable('nature_test'));
        $this->folder = sys_get_temp_dir() . '/yeswiki-nature-' . uniqid();
        $this->id = self::createLegacyForm($wiki, ['bn_label_nature' => "Formulaire d'été", 'bn_template' => self::TEMPLATE, 'bn_description' => "Ligne 1\nLigne \"2\"", 'bn_activitypub_enable' => '1']);
        $this->db->query("DROP TABLE IF EXISTS `{$this->table}`");
        $this->db->query("CREATE TABLE `{$this->table}` LIKE " . $this->db->prefixTable('nature'));
        $this->db->query("INSERT INTO `{$this->table}` SELECT * FROM " . $this->db->prefixTable('nature') . " WHERE bn_id_nature = '{$this->id}'");
        self::deleteLegacyForm($wiki, $this->id);
    }

    protected function tearDown(): void
    {
        $this->forms->delete($this->id);
        $this->db->query("DROP TABLE IF EXISTS `{$this->table}`");
        array_map('unlink', $this->backups());
        if (is_dir($this->folder)) {
            rmdir($this->folder);
        } elseif (is_file($this->folder)) {
            unlink($this->folder);
        }
    }

    private function row(): array
    {
        return $this->db->loadSingle("SELECT * FROM `{$this->table}`");
    }

    private function exists(): bool
    {
        return $this->db->count("SHOW TABLES LIKE '{$this->table}'") > 0;
    }

    private function backups(): array
    {
        return glob($this->folder . '/*') ?: [];
    }

    private function migrate(): void
    {
        $migration = new class($this->folder) extends \DropTableNature {
            public function __construct(string $folder)
            {
                $this->tableName = 'nature_test';
                $this->backupFolder = $folder;
            }
        };
        $migration->setWiki($GLOBALS['wiki']);
        $migration->setDbService($this->db);
        $migration->setParams($GLOBALS['wiki']->services->get(ParameterBagInterface::class));
        $migration->run();
    }

    private function assertTheTableStays(string $reason): void
    {
        try {
            $this->migrate();
            $this->fail('the migration should refuse');
        } catch (\Exception $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }
        $this->assertTrue($this->exists());
        $this->assertSame([], $this->backups());
    }

    public function testAVerifiedTableIsDroppedAndItsBackupRestoresIt(): void
    {
        $row = $this->row();
        $this->forms->importLegacyForm($row);

        $this->migrate();

        $this->assertFalse($this->exists());
        $this->assertCount(1, $this->backups());
        mysqli_multi_query($this->db->getLink(), file_get_contents($this->backups()[0]));
        while (mysqli_more_results($this->db->getLink()) && mysqli_next_result($this->db->getLink())) {
        }
        $this->assertSame($row, $this->row());
    }

    public function testAFormWithoutAPageKeepsTheTable(): void
    {
        $this->assertTheTableStays("form {$this->id} (Formulaire d'été) has no page");
    }

    public function testAFormThatDiffersFromItsPageKeepsTheTable(): void
    {
        $this->forms->importLegacyForm($this->row());
        $this->db->query("UPDATE `{$this->table}` SET bn_template = CONCAT(bn_template, '\ntexte***bf_perdu***Perdu***255***255*** *** *** ***')");

        $this->assertTheTableStays('differs from its page');
    }

    public function testAFormEditedSinceItBecameAPageIsNotAProblem(): void
    {
        $tag = $this->forms->importLegacyForm($this->row());
        $pages = $this->db->prefixTable('pages');
        $this->db->query("UPDATE {$pages} SET time = '2020-01-01 00:00:00' WHERE tag = '{$tag}'");
        $this->forms->update(['bn_label_nature' => 'Renommé'] + $this->forms->getOne($this->id));
        $this->assertSame(2, $this->db->count("SELECT id FROM {$pages} WHERE tag = '{$tag}'"));

        $this->migrate();

        $this->assertFalse($this->exists());
    }

    public function testAnUnwritableBackupKeepsTheTable(): void
    {
        $this->forms->importLegacyForm($this->row());
        file_put_contents($this->folder, '');

        $this->assertTheTableStays('could not be created');
    }

    public function testAWikiWithoutTheTableIsLeftAlone(): void
    {
        $this->db->query("DROP TABLE `{$this->table}`");

        $this->migrate();

        $this->assertSame([], $this->backups());
    }
}
