<?php

namespace YesWiki\Content\Scheduler;

use Symfony\Component\Scheduler\RecurringMessage;
use YesWiki\Content\Message\PurgeClosedSuggestions;
use YesWiki\Content\Message\PurgeSuggestedFiles;
use YesWiki\Content\Message\PurgeTagAliases;
use YesWiki\Content\Message\RemindOwnersOfSuggestions;
use YesWiki\Content\Message\TellOwnersOfSharedEdits;
use YesWiki\Kernel\Queue\ProvidesSchedule;
use YesWiki\Kernel\Scheduler\KernelSchedule;

/** The mails about content that go out every morning, in the wiki's timezone, and the housekeeping of suggestions and of the aliases of renamed content. */
class ContentSchedule implements ProvidesSchedule
{
    public const SHARED_EDITS_CRON = '30 7 * * *';

    public const SUGGESTION_REMINDER_CRON = '40 7 * * *';

    public function recurringMessages(): array
    {
        return [
            RecurringMessage::cron(self::SHARED_EDITS_CRON, new TellOwnersOfSharedEdits()),
            RecurringMessage::cron(self::SUGGESTION_REMINDER_CRON, new RemindOwnersOfSuggestions()),
            RecurringMessage::every(KernelSchedule::HOUSEKEEPING_EVERY, new PurgeClosedSuggestions()),
            RecurringMessage::every(KernelSchedule::HOUSEKEEPING_EVERY, new PurgeSuggestedFiles()),
            RecurringMessage::every(KernelSchedule::HOUSEKEEPING_EVERY, new PurgeTagAliases()),
        ];
    }
}
