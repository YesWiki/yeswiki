<?php

namespace YesWiki\Content\Message;

use YesWiki\Kernel\Queue\ScheduledTask;

/** "Tell the owners what was edited through their share links", once a day. */
final class TellOwnersOfSharedEdits implements ScheduledTask
{
    public function taskId(): string
    {
        return 'shared-edits-digest';
    }

    public function label(): string
    {
        return _t('MAINTENANCE_TASK_SHARED_EDITS');
    }
}
