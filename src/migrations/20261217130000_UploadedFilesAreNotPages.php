<?php

use YesWiki\Core\YesWikiMigration;
use YesWiki\Kernel\Service\DataFolderGuard;

/** Adds to files/.htaccess the rules that keep Apache from serving an uploaded file as a page of the wiki. */
class UploadedFilesAreNotPages extends YesWikiMigration
{
    public function run()
    {
        foreach (DataFolderGuard::guard(YESWIKI_INSTANCE_DIR) as $folder) {
            $this->say("{$folder}/.htaccess now keeps its files from being served as pages");
        }
    }
}
