<?php

namespace YesWiki\Content\Message;

use YesWiki\Kernel\Queue\ScheduledTask;

/** "Drop the aliases of renamed content past their time", a step of the wiki's housekeeping (webdav 22). */
final class PurgeTagAliases implements ScheduledTask
{
    public function taskId(): string
    {
        return 'tag-aliases';
    }

    public function label(): string
    {
        return _t('MAINTENANCE_TASK_TAG_ALIASES');
    }
}
