<?php

namespace YesWiki\Content\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Kernel\Service\HibernationService;

/** Deletes the decided suggestions past Suggestions::CLOSED_KEPT_DAYS, once the wiki is awake. */
#[AsMessageHandler]
final class PurgeClosedSuggestionsHandler
{
    public function __construct(
        private readonly Suggestions $suggestions,
        private readonly HibernationService $hibernation,
    ) {
    }

    public function __invoke(PurgeClosedSuggestions $task): void
    {
        if (!$this->hibernation->isWikiHibernatedNow()) {
            $this->suggestions->purgeClosed();
        }
    }
}
