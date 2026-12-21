<?php

namespace YesWiki\Test\Core\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Core\Service\DbService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * Results already read are kept until something is written.
 */
class DbServiceReadCacheTest extends YesWikiTestCase
{
    public static function queries(): array
    {
        return [
            'select' => ['SELECT 2 AS two', true],
            'with then select' => ['WITH t AS (SELECT 2 AS two) SELECT two FROM t', true],
            'recursive with, on several lines' => ["\n WITH RECURSIVE t AS (\nSELECT 2 AS two) SELECT two FROM t", true],
            'with that deletes' => ['WITH t AS (SELECT 2 AS two) DELETE FROM missing_table WHERE 1 = 0', false],
            'update' => ['UPDATE missing_table SET a = 1 WHERE 1 = 0', false],
        ];
    }

    #[DataProvider('queries')]
    public function testOnlyAWriteEmptiesTheCache(string $query, bool $kept)
    {
        $db = $this->getWiki()->services->get(DbService::class);
        $db->loadAll('SELECT 1 AS one');
        $db->query($query);

        $this->assertSame($kept, isset($this->cache($db)['SELECT 1 AS one']));
    }

    public function testAResultCanBeLeftOutOfTheCache()
    {
        $db = $this->getWiki()->services->get(DbService::class);

        $this->assertSame([['three' => '3']], $db->loadAll('SELECT 3 AS three', false));
        $this->assertArrayNotHasKey('SELECT 3 AS three', $this->cache($db));
    }

    private function cache(DbService $db): array
    {
        return (new \ReflectionProperty(DbService::class, 'readCache'))->getValue($db);
    }
}
