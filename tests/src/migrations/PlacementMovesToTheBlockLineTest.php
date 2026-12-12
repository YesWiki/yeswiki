<?php

namespace YesWiki\Test\Core\Migrations;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** Alignment classes leave the component tags of every revision and every entry text for the block line. */
class PlacementMovesToTheBlockLineTest extends YesWikiTestCase
{
    private const TAG = 'TestPlacementMovesToTheBlockLine';

    public static function setUpBeforeClass(): void
    {
        self::getWiki();
        require_once 'src/migrations/20261212120000_PlacementMovesToTheBlockLine.php';
    }

    public function testOldRevisionsAndEntryFieldsAreRewrittenAndASecondRunChangesNothing(): void
    {
        $wiki = $this->getWiki();
        $db = $wiki->services->get(DbService::class);
        $pages = $db->prefixTable('pages');

        $this->insertRevision($db, $pages, PageBody::encode([
            'content' => '{{attach file="a.jpg" class="center lightshadow"}}',
        ]), 'N');
        $this->insertRevision($db, $pages, PageBody::encode([
            'content' => 'Voir {{button link="P" text="Go" class="pull-right"}} ici',
            'bf_description' => '{{video id="x" class="pull-right"}}',
        ]), 'Y');

        try {
            $this->runMigration($wiki, $db);

            [$old, $latest] = $this->bodies($db, $pages);
            $this->assertSame("{.yw-text-center .yw-shadow-sm}\n{{attach file=\"a.jpg\"}}", $old['content']);
            $this->assertSame('Voir {{button link="P" text="Go"}} ici', $latest['content']);
            $this->assertSame("{.yw-text-right}\n{{video id=\"x\"}}", $latest['bf_description']);

            $before = $this->bodies($db, $pages);
            $this->runMigration($wiki, $db);
            $this->assertSame($before, $this->bodies($db, $pages));
        } finally {
            $db->query("DELETE FROM {$pages} WHERE tag = ?", [self::TAG]);
        }
    }

    private function runMigration(\YesWiki\Core\YesWikiRuntime $wiki, DbService $db): void
    {
        $migration = new \PlacementMovesToTheBlockLine();
        $migration->setServices($wiki->services);
        $migration->setDbService($db);
        $migration->setParams($wiki->services->get(ParameterBagInterface::class));
        $migration->run();
    }

    private function insertRevision(DbService $db, string $pages, string $body, string $latest): void
    {
        $db->query(
            "INSERT INTO {$pages} (tag, {$db->quoteIdentifier('time')}, body, owner,"
            . " {$db->quoteIdentifier('user')}, latest, type, parent)"
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [self::TAG, '2026-01-01 00:00:00', $body, '', '', $latest, 'page', '']
        );
    }

    /** @return list<array<string, mixed>> */
    private function bodies(DbService $db, string $pages): array
    {
        return array_map(
            static fn (array $row): array => PageBody::decode((string)$row['body']),
            $db->loadAll("SELECT body FROM {$pages} WHERE tag = ? ORDER BY id", [self::TAG])
        );
    }
}
