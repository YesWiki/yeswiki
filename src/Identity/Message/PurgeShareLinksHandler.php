<?php

namespace YesWiki\Identity\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use YesWiki\Identity\Service\ShareLinks;

/** Deletes the share links past ShareLinks::KEPT_AFTER_EXPIRY. */
#[AsMessageHandler]
final class PurgeShareLinksHandler
{
    public function __construct(
        private readonly ShareLinks $links,
    ) {
    }

    public function __invoke(PurgeShareLinks $task): void
    {
        $this->links->purge();
    }
}
