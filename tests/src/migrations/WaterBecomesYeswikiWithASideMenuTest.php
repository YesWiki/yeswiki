<?php

namespace YesWiki\Test\Core\Migrations;

use YesWiki\Render\Service\LayoutService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A wiki that wore Doryphore's water theme lands on the default theme with a side menu. */
class WaterBecomesYeswikiWithASideMenuTest extends YesWikiTestCase
{
    public static function setUpBeforeClass(): void
    {
        self::getWiki();
        require_once 'src/migrations/20261224140000_WaterBecomesYeswikiWithASideMenu.php';
    }

    public function testAWaterWikiGetsTheDefaultThemeAndALeftMenu(): void
    {
        $changes = \WaterBecomesYeswikiWithASideMenu::changesFor([
            'favorite_theme' => 'water',
            'favorite_squelette' => '1col.vertical-menu.tpl.html',
        ]);

        $this->assertSame(THEME_PAR_DEFAUT, $changes['favorite_theme']);
        $this->assertSame(CSS_PAR_DEFAUT, $changes['favorite_style']);
        $this->assertSame(SQUELETTE_PAR_DEFAUT, $changes['favorite_squelette']);
        $this->assertSame('', $changes['favorite_preset']);
        $this->assertSame('left', $changes[LayoutService::NAVBAR_POSITION]);
    }

    /** The upgrade from Doryphore has already written `top` by the time this runs. */
    public function testTheTopMenuTheUpgradeWroteGivesWay(): void
    {
        $changes = \WaterBecomesYeswikiWithASideMenu::changesFor([
            'favorite_theme' => 'water',
            LayoutService::NAVBAR_POSITION => 'top',
        ]);

        $this->assertSame('left', $changes[LayoutService::NAVBAR_POSITION]);
    }

    public function testAnyOtherThemeIsLeftAlone(): void
    {
        $this->assertSame([], \WaterBecomesYeswikiWithASideMenu::changesFor(['favorite_theme' => 'margot']));
        $this->assertSame([], \WaterBecomesYeswikiWithASideMenu::changesFor([]));
    }
}
