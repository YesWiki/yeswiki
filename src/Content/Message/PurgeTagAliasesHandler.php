<?php

namespace YesWiki\Content\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use YesWiki\Content\Service\TagRename;
use YesWiki\Kernel\Service\HibernationService;

/** Drops the aliases past `tag_alias_days` whose links are rewritten, once the wiki is awake. */
#[AsMessageHandler]
final class PurgeTagAliasesHandler
{
    public function __construct(
        private readonly TagRename $rename,
        private readonly HibernationService $hibernation,
    ) {
    }

    public function __invoke(PurgeTagAliases $task): void
    {
        if (!$this->hibernation->isWikiHibernatedNow()) {
            $this->rename->purgeExpired();
        }
    }
}
