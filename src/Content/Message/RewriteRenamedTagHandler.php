<?php

namespace YesWiki\Content\Message;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use YesWiki\Content\Service\TagRename;
use YesWiki\Search\Service\SearchIndexer;
use YesWiki\WebDav\Service\FileNames;

/** Rewrites one span of revisions and asks for the next; after the last one, the triples, then the alias may end. A synced file kept as it was sent is dropped when its links changed. Running a span twice changes nothing. */
#[AsMessageHandler]
final class RewriteRenamedTagHandler
{
    public const SPAN = 20000;

    public function __construct(
        private readonly TagRename $rename,
        private readonly SearchIndexer $search,
        private readonly MessageBusInterface $bus,
        private readonly FileNames $files,
    ) {
    }

    public function __invoke(RewriteRenamedTag $step): void
    {
        $upTo = $this->rename->revisionAfter($step->after, self::SPAN);
        $changed = $this->rename->rewriteRevisions($step->tag, $step->newTag, $step->after, $upTo ?? PHP_INT_MAX);
        $this->search->enqueue($changed);
        foreach ($changed as $tag) {
            $this->files->note($tag, ['sent' => null]);
        }
        if ($upTo !== null) {
            $this->bus->dispatch(new RewriteRenamedTag($step->tag, $step->newTag, $upTo));

            return;
        }
        $this->rename->rewriteTriples($step->tag, $step->newTag);
        $this->rename->markRewritten($step->tag);
    }
}
