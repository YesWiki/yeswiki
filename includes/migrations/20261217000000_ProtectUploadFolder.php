<?php

use YesWiki\Attach\Service\UploadFolderProtection;
use YesWiki\Core\YesWikiMigration;

/** Keeps Apache from letting browsers read uploaded files as pages of the wiki. */
class ProtectUploadFolder extends YesWikiMigration
{
    public function run()
    {
        $this->wiki->services->get(UploadFolderProtection::class)->install();
    }
}
