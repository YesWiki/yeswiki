<?php

namespace YesWiki\Content\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use YesWiki\Content\Service\SuggestionReminder;
use YesWiki\Kernel\Service\HibernationService;

/** Sends the day's reminders; a hibernated wiki sends them the next day. */
#[AsMessageHandler]
final class RemindOwnersOfSuggestionsHandler
{
    public function __construct(
        private readonly SuggestionReminder $reminder,
        private readonly HibernationService $hibernation,
    ) {
    }

    public function __invoke(RemindOwnersOfSuggestions $task): void
    {
        if (!$this->hibernation->isWikiHibernatedNow()) {
            $this->reminder->send();
        }
    }
}
