<?php

use YesWiki\Content\Service\EntryUploads;
use YesWiki\Core\YesWikiMigration;

/** The pictures and files uploaded in entries before the wiki had File Content become some, so that the file picker and the synchronised folders show them. */
class EntryUploadsBecomeFiles extends YesWikiMigration
{
    private const LISTED = 20;

    private const SENTENCES = [
        'kept' => 'upload(s) also stay in files/, since something else names them',
        'missing' => 'file(s) that entries name are not in files/, their entry was left as it is',
        'restricted' => 'file(s) were left as they are, their field having its own readers',
        'failed' => 'file(s) could not be copied and were left as they are',
    ];

    public function run()
    {
        $report = $this->getService(EntryUploads::class)->becomeFiles();

        if ($report['files'] > 0) {
            $this->say("{$report['files']} upload(s) of " . count($report['entries']) . " entries became files of the wiki, with their entry's owner and readers.");
        }
        foreach (self::SENTENCES as $key => $sentence) {
            if ($report[$key] !== []) {
                $this->say(count($report[$key]) . " {$sentence}: " . implode(', ', array_slice($report[$key], 0, self::LISTED)) . (count($report[$key]) > self::LISTED ? ', …' : ''));
            }
        }
    }
}
