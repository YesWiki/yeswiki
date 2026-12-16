<?php

use YesWiki\Core\YesWikiMigration;
use YesWiki\Search\Service\SearchIndexer;

/**
 * The index drops what was deleted, then every Content is queued once, so that each row says what its read ACL and its form say now.
 */
class TheSearchIndexFollowsTheReadRights extends YesWikiMigration
{
    public function run()
    {
        $indexer = $this->getService(SearchIndexer::class);
        $indexer->forgetDeleted();
        $queued = $indexer->enqueueEverything();
        $this->say("{$queued} Content(s) handed to the background queue for reindexing");
    }
}
