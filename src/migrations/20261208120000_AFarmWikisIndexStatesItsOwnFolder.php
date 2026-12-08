<?php

use YesWiki\Core\YesWikiMigration;
use YesWiki\Kernel\Service\InstanceEntryPoints;

/** A farm wiki's index.php written by `core:create-instance` until now never named its folder, so under FrankenPHP it could run as the wiki served before it. */
class AFarmWikisIndexStatesItsOwnFolder extends YesWikiMigration
{
    public function run()
    {
        if (InstanceEntryPoints::repair(YESWIKI_INSTANCE_DIR)) {
            $this->say('index.php now states this wiki\'s own folder');
        }
    }
}
