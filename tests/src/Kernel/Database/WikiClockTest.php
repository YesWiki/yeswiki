<?php

namespace YesWiki\Test\Kernel\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\PageManager;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** What the wiki dates in SQL is on the wiki's own clock, whatever timezone the database server runs in. */
class WikiClockTest extends YesWikiTestCase
{
    private const TAG = 'WikiClockPage';

    private string $timezoneWas = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->timezoneWas = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezoneWas);
        self::getWiki()->services->get(PageManager::class)->deleteOrphaned(self::TAG);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function timezones(): array
    {
        return ['far behind' => ['Pacific/Honolulu'], 'far ahead' => ['Pacific/Auckland']];
    }

    #[DataProvider('timezones')]
    public function testASavedPageIsDatedOnTheWikisClock(string $timezone): void
    {
        date_default_timezone_set($timezone);
        $pages = self::getWiki()->services->get(PageManager::class);
        $before = time();
        $pages->save(self::TAG, ['content' => 'bonjour'], '', true, null, PageType::PAGE);
        $time = (string)($pages->getOne(self::TAG, null, false)['time'] ?? '');

        $this->assertGreaterThanOrEqual($before, strtotime($time), $time);
        $this->assertLessThanOrEqual(time(), strtotime($time), $time);
    }

    public function testAnAgeIsCountedOnTheSameClock(): void
    {
        date_default_timezone_set('Pacific/Auckland');
        $db = self::getWiki()->services->get(DbService::class);

        $this->assertEqualsWithDelta(time() - 3 * 3600, strtotime(trim($db->dateSubHours(3), "'")), 5);
        $this->assertEqualsWithDelta(strtotime('-7 days'), strtotime(trim($db->dateSubDays(7), "'")), 5);
    }
}
