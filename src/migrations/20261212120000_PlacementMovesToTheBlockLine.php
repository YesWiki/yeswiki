<?php

use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PositioningRewriter;
use YesWiki\Core\YesWikiMigration;
use YesWiki\Kernel\Database\SqlParameters;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Search\Service\SearchIndexer;

/** The alignment and float classes of `{{attach}}`, `{{video}}`, `{{pdf}}`, `{{button}}` and `{{section}}` move to the block's `{...}` line, in every revision. */
class PlacementMovesToTheBlockLine extends YesWikiMigration
{
    public function run()
    {
        $db = $this->getService(DbService::class);
        $rewriter = $this->getService(PositioningRewriter::class);
        $pages = $db->prefixTable('pages');

        $rows = $db->loadAll(
            "SELECT id, tag, body FROM {$pages} WHERE " . $db->jsonAsText('body')
            . ' LIKE ?' . SqlParameters::LIKE_CLAUSE_SUFFIX,
            [SqlParameters::likeContains('class=')]
        );

        $rewritten = [];
        $inlinePages = [];
        foreach ($rows as $row) {
            $inline = 0;
            $body = $rewriter->rewriteBody(PageBody::decode((string)$row['body']), $inline);
            if ($body === null) {
                continue;
            }
            $db->query(
                "UPDATE {$pages} SET body = ? WHERE id = ?",
                [PageBody::encode($body), (string)$row['id']]
            );
            $rewritten[(string)$row['tag']] = true;
            if ($inline > 0) {
                $inlinePages[(string)$row['tag']] = true;
            }
        }

        $this->getService(SearchIndexer::class)->enqueue(array_keys($rewritten));

        if ($rewritten !== []) {
            $this->say(
                'alignment and float classes moved to the block line in ' . count($rewritten)
                . ' page(s), across all revisions: ' . implode(', ', array_keys($rewritten))
            );
        }
        if ($inlinePages !== []) {
            $this->say(
                'components inside a paragraph lost their alignment, with no line of their own to carry it; check: '
                . implode(', ', array_keys($inlinePages))
            );
        }
    }
}
