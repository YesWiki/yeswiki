<?php

namespace YesWiki\Identity\Message;

use YesWiki\Kernel\Queue\ScheduledTask;

/** "Forget the share links that expired long ago", a step of the wiki's housekeeping. */
final class PurgeShareLinks implements ScheduledTask
{
    public function taskId(): string
    {
        return 'share-links';
    }

    public function label(): string
    {
        return _t('MAINTENANCE_TASK_SHARE_LINKS');
    }
}
