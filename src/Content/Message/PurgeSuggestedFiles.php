<?php

namespace YesWiki\Content\Message;

use YesWiki\Kernel\Queue\ScheduledTask;

/** "Delete the files no suggestion shows any more", a step of the wiki's housekeeping. */
final class PurgeSuggestedFiles implements ScheduledTask
{
    public function taskId(): string
    {
        return 'suggested-files';
    }

    public function label(): string
    {
        return _t('MAINTENANCE_TASK_SUGGESTED_FILES');
    }
}
