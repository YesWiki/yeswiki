<?php

use YesWiki\Core\YesWikiMigration;

/** A suggestion holds whole texts, and a trashed page all its triples in one: MySQL's TEXT stops at 64 KB. */
class TriplesHoldLongValues extends YesWikiMigration
{
    public function run()
    {
        if ($this->dbService->getDriver() === 'mysql') {
            $this->dbService->query("ALTER TABLE {$this->dbService->prefixTable('triples')} MODIFY COLUMN `value` MEDIUMTEXT NOT NULL");
        }
    }
}
