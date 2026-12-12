<?php

namespace YesWiki\Test\Content;

use YesWiki\Content\Service\FavoritesManager;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A user's favorites are theirs alone, on every database driver. */
class FavoritesManagerTest extends YesWikiTestCase
{
    private const PAGE = 'FavoritesManagerTestPage';

    protected function tearDown(): void
    {
        $this->getWiki()->services->get(TripleStore::class)->delete(self::PAGE, FavoritesManager::TYPE_URI, null, '', '');
        parent::tearDown();
    }

    public function testAFavoriteIsFoundForItsUserOnly(): void
    {
        $services = $this->getWiki()->services;
        $services->get(TripleStore::class)->create(self::PAGE, FavoritesManager::TYPE_URI, (string)json_encode(['user' => 'FavAxb', 'date' => '2026-01-01 00:00:00']), '', '');
        $favorites = $services->get(FavoritesManager::class);

        $this->assertTrue($favorites->isUserFavorite('FavAxb', self::PAGE));
        $this->assertSame([self::PAGE], array_column($favorites->getUserFavorites('FavAxb'), 'resource'));
        $this->assertFalse($favorites->isUserFavorite('FavA_b', self::PAGE), 'an underscore in a name is not a wildcard');
        $this->assertSame([], $favorites->getUserFavorites('FavA_b'));
        $this->assertSame([], $favorites->getUserFavorites('FavAx'));
    }
}
