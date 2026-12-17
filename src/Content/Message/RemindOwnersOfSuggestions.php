<?php

namespace YesWiki\Content\Message;

use YesWiki\Kernel\Queue\ScheduledTask;

/** "Remind the owners of the suggestions nobody decided", once a day. */
final class RemindOwnersOfSuggestions implements ScheduledTask
{
    public function taskId(): string
    {
        return 'suggestion-reminder';
    }

    public function label(): string
    {
        return _t('MAINTENANCE_TASK_SUGGESTION_REMINDER');
    }
}
