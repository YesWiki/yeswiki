<?php

use YesWiki\Bazar\Service\FormManager;
use YesWiki\Core\YesWikiMigration;

/**
 * Once every form of the `nature` table is found in its form page, saves the table in private/backups and drops it.
 * A single form missing or different keeps the table and says which one.
 */
class DropTableNature extends YesWikiMigration
{
    protected string $tableName = 'nature';
    protected string $backupFolder = 'private/backups';

    public function run()
    {
        if (!$this->tableExists()) {
            return;
        }
        $formManager = $this->getService(FormManager::class);
        $this->refuseOutdatedCode($formManager);
        $rows = $this->rows();
        $problems = array_filter(array_map(fn ($row) => $this->problemWith($row, $formManager), $rows));
        if (!empty($problems)) {
            $more = count($problems) > 10 ? ' ... (' . count($problems) . ')' : '';
            throw new Exception("the {$this->tableName} table is kept: " . implode('; ', array_slice($problems, 0, 10)) . $more);
        }
        $backup = $this->backup($rows);
        $this->dbService->query("DROP TABLE `{$this->table()}`");
        if ($this->tableExists()) {
            @unlink($backup);
            throw new Exception("the {$this->tableName} table could not be dropped");
        }
    }

    private function table(): string
    {
        return trim($this->dbService->prefixTable($this->tableName));
    }

    private function tableExists(): bool
    {
        return $this->dbService->count("SHOW TABLES LIKE '" . addcslashes($this->dbService->escape($this->table()), '_%') . "'") > 0;
    }

    private function rows(): array
    {
        $result = $this->dbService->query("SELECT * FROM `{$this->table()}` ORDER BY bn_id_nature");
        if (!$result instanceof mysqli_result) {
            throw new Exception("the {$this->tableName} table could not be read");
        }

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    /** What is wrong with the form page of this row, or null; an edited page is right when an older revision matches. */
    private function problemWith(array $row, FormManager $formManager): ?string
    {
        $form = "form {$row['bn_id_nature']} ({$row['bn_label_nature']})";
        $tag = $formManager->getPageTagFromId($row['bn_id_nature']);
        if ($tag === null) {
            return "$form has no page";
        }
        $pages = $this->dbService->prefixTable('pages');
        foreach (["AND latest = 'Y'", "AND latest <> 'Y' ORDER BY time"] as $revisions) {
            foreach ($this->dbService->loadAll("SELECT body FROM {$pages} WHERE tag = '{$this->dbService->escape($tag)}' {$revisions}") as $page) {
                if ($formManager->holdsLegacyForm((string)$page['body'], $row)) {
                    return null;
                }
            }
        }

        return "$form differs from its page $tag";
    }

    /** Writes the table as SQL, checks the file and returns its path. */
    private function backup(array $rows): string
    {
        if (!is_dir($this->backupFolder) && !@mkdir($this->backupFolder, 0750, true)) {
            throw new Exception("{$this->backupFolder} could not be created, the {$this->tableName} table is kept");
        }
        $sql = $this->dump($rows);
        $path = "{$this->backupFolder}/table_{$this->table()}_" . date('Y-m-d_H-i-s') . '.sql';
        $written = @file_put_contents($path, $sql);
        @chmod($path, 0600);
        if ($written !== strlen($sql) || @hash_file('sha256', $path) !== hash('sha256', $sql)) {
            @unlink($path);
            throw new Exception("$path could not be written, the {$this->tableName} table is kept");
        }

        return $path;
    }

    private function dump(array $rows): string
    {
        $create = $this->dbService->loadSingle("SHOW CREATE TABLE `{$this->table()}`")['Create Table'] ?? '';
        if ($create === '') {
            throw new Exception("the {$this->tableName} table could not be described");
        }
        $sql = 'SET NAMES ' . mysqli_character_set_name($this->dbService->getLink()) . ";\n\n" . $create . ";\n\n";
        foreach ($rows as $row) {
            $columns = implode(', ', array_map(fn ($column) => "`$column`", array_keys($row)));
            $values = implode(', ', array_map(fn ($value) => $value === null ? 'NULL' : "'" . $this->dbService->escape($value) . "'", $row));
            $sql .= "INSERT INTO `{$this->table()}` ($columns) VALUES ($values);\n";
        }

        return $sql;
    }

    /** Stops while PHP's opcode cache still serves the classes of the previous version. */
    private function refuseOutdatedCode(object $formManager): void
    {
        if (!method_exists($formManager, 'holdsLegacyForm')) {
            throw new Exception('PHP sert encore l\'ancienne version du wiki, rechargez cette page dans quelques secondes / PHP still runs the previous version, reload this page in a few seconds');
        }
    }
}
