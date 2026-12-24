<?php

use YesWiki\Content\Entity\PageBody;
use YesWiki\Core\YesWikiMigration;
use YesWiki\Kernel\Database\SqlParameters;
use YesWiki\Kernel\Service\Replication;
use YesWiki\Kernel\Service\WikiSettings;

/** The files picked before were stored with the wiki's address, which broke them when the wiki moved: every revision and setting now holds them without it. */
class FileAddressesLoseTheWikisOwn extends YesWikiMigration
{
    private const ADDRESS = 'api/files/';

    public function run()
    {
        if (Replication::isOn()) {
            $this->say('The replicas of the previous release cannot read the new form of a file address: each content takes it the next time it is saved.');

            return;
        }
        $contents = $this->contents();
        $settings = $this->settings();
        if ($contents + $settings > 0) {
            $this->say("The addresses of the wiki's own files no longer hold its domain name: {$contents} content(s) and {$settings} setting(s) rewritten.");
        }
    }

    public function contents(): int
    {
        $pages = $this->dbService->prefixTable('pages');
        $changed = [];
        foreach ($this->dbService->loadAll("SELECT id, tag, body FROM {$pages} WHERE {$this->dbService->jsonAsText('body')} LIKE ?" . SqlParameters::LIKE_CLAUSE_SUFFIX, [SqlParameters::likeContains(self::ADDRESS)]) as $row) {
            $body = json_decode((string)$row['body'], true);
            if (is_array($body) && PageBody::encode($body) !== PageBody::json($body)) {
                $this->dbService->query("UPDATE {$pages} SET body = ? WHERE id = ?", [PageBody::encode($body), (string)$row['id']]);
                $changed[(string)$row['tag']] = true;
            }
        }

        return count($changed);
    }

    public function settings(): int
    {
        $changed = [];
        foreach ($this->dbService->loadAll("SELECT property, value FROM {$this->dbService->prefixTable('triples')} WHERE resource = ? AND value LIKE ?" . SqlParameters::LIKE_CLAUSE_SUFFIX, [WikiSettings::RESOURCE, SqlParameters::likeContains(self::ADDRESS)]) as $row) {
            $value = [json_decode((string)$row['value'], true)];
            if (PageBody::encode($value) !== PageBody::json($value)) {
                $changed[substr((string)$row['property'], strlen(WikiSettings::PREFIX))] = $value[0];
            }
        }
        $this->getService(WikiSettings::class)->store($changed);

        return count($changed);
    }
}
