<?php

namespace YesWiki\Content\Service;

/** What waits for the current person's decision: changes suggested on a Content and entries proposed to a form. */
class PendingDecisions
{
    public function __construct(
        private readonly Suggestions $suggestions,
        private readonly ProposedEntries $proposedEntries,
    ) {
    }

    public function count(): int
    {
        return count($this->suggestions->toDecide()) + count($this->proposedEntries->toDecide());
    }
}
