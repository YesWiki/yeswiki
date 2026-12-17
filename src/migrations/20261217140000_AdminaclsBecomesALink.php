<?php

use YesWiki\Content\Entity\PageBody;
use YesWiki\Core\YesWikiMigration;
use YesWiki\Search\Service\SearchIndexer;

/** `{{adminacls}}` is gone: the pages that call it get a link to `admin/content`, where rights are set on many pages at once. */
class AdminaclsBecomesALink extends YesWikiMigration
{
    private const CALL = '/\{\{\s*adminacls(?![\w-])(?:(?!\}\}).)*\}\}/si';

    public function run()
    {
        $pages = $this->dbService->prefixTable('pages');
        $text = 'LOWER(' . $this->dbService->jsonAsText('body') . ')';
        $changed = [];
        foreach ($this->dbService->loadAll("SELECT id, tag, body FROM {$pages} WHERE {$text} LIKE ?", ['%adminacls%']) as $row) {
            $body = PageBody::decode((string)$row['body']);
            $new = self::rewritten($body);
            if ($new === $body) {
                continue;
            }
            $this->dbService->query("UPDATE {$pages} SET body = ? WHERE id = ?", [PageBody::encode($new), (string)$row['id']]);
            $changed[(string)$row['tag']] = true;
        }
        if ($changed === []) {
            return;
        }

        $tags = array_map('strval', array_keys($changed));
        $this->getService(SearchIndexer::class)->enqueue($tags);
        $this->say('{{adminacls}} became a link to admin/content on ' . count($tags) . ' page(s): ' . implode(', ', $tags) . '.');
    }

    /**
     * The body with a link in place of each call, in every text it holds.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    public static function rewritten(array $body): array
    {
        $link = '[' . _t('AB_management_gererdroits_label') . '](admin/content)';
        array_walk_recursive($body, static function (&$value) use ($link): void {
            if (is_string($value)) {
                $value = (string)preg_replace_callback(self::CALL, static fn (): string => $link, $value);
            }
        });

        return $body;
    }
}
