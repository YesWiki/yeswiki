<?php

namespace YesWiki\Content\Message;

use YesWiki\Kernel\Queue\ScheduledTask;

/** "Forget the suggestions decided long ago", a step of the wiki's housekeeping. */
final class PurgeClosedSuggestions implements ScheduledTask
{
    public function taskId(): string
    {
        return 'closed-suggestions';
    }

    public function label(): string
    {
        return _t('MAINTENANCE_TASK_CLOSED_SUGGESTIONS');
    }
}
