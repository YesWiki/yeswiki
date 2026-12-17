<?php

namespace YesWiki\Content\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use YesWiki\Content\Service\SharedEditsDigest;
use YesWiki\Kernel\Service\HibernationService;

/** Sends the day's mails; a hibernated wiki sends them the next day. */
#[AsMessageHandler]
final class TellOwnersOfSharedEditsHandler
{
    public function __construct(
        private readonly SharedEditsDigest $digest,
        private readonly HibernationService $hibernation,
    ) {
    }

    public function __invoke(TellOwnersOfSharedEdits $task): void
    {
        if (!$this->hibernation->isWikiHibernatedNow()) {
            $this->digest->send();
        }
    }
}
