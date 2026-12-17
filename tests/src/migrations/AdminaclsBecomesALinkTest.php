<?php

namespace YesWiki\Test\Core\Migrations;

use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** `{{adminacls}}` gives way to a link to the screen that took its place. */
class AdminaclsBecomesALinkTest extends YesWikiTestCase
{
    public static function setUpBeforeClass(): void
    {
        self::getWiki();
        require_once 'src/migrations/20261217140000_AdminaclsBecomesALink.php';
    }

    public function testEveryCallIsReplacedAndNothingElse(): void
    {
        $link = '[' . _t('AB_management_gererdroits_label') . '](admin/content)';

        $this->assertSame(
            ['content' => "Avant {$link} et {$link}\n{{adminaclsother}}", 'deep' => ['note' => $link], 'number' => 3],
            \AdminaclsBecomesALink::rewritten(['content' => "Avant {{adminacls}} et {{ AdminAcls filter=\"pages\"}}\n{{adminaclsother}}", 'deep' => ['note' => '{{adminacls}}'], 'number' => 3])
        );
    }
}
