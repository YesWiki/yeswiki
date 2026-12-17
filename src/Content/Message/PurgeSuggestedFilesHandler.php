<?php

namespace YesWiki\Content\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use YesWiki\Content\Service\ProposedEntries;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Kernel\Service\HibernationService;

/** Deletes the files whose suggestion is gone, and what proposed entries left behind, once the wiki is awake. */
#[AsMessageHandler]
final class PurgeSuggestedFilesHandler
{
    public function __construct(
        private readonly Suggestions $suggestions,
        private readonly ProposedEntries $proposals,
        private readonly HibernationService $hibernation,
    ) {
    }

    public function __invoke(PurgeSuggestedFiles $task): void
    {
        if (!$this->hibernation->isWikiHibernatedNow()) {
            $this->suggestions->purgeFiles();
            $this->proposals->purge();
        }
    }
}
