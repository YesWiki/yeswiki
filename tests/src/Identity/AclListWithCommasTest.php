<?php

namespace YesWiki\Test\Identity;

use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** An ACL written on one line with commas, as the settings screen and a section's visibility allow, reads as one entry per line. */
class AclListWithCommasTest extends YesWikiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->getWiki()->services->get(AuthenticationService::class)->logout();
    }

    public function testEveryEntryOfACommaListIsChecked(): void
    {
        $acl = $this->getWiki()->services->get(AclService::class);

        $this->assertTrue($acl->check('@admins, *', null, false));
        $this->assertFalse($acl->check('@admins,+', null, false));
    }

    public function testACommaListReadsAsTheSameListOnSeveralLines(): void
    {
        $acl = $this->getWiki()->services->get(AclService::class);

        foreach (['!*, *', '!+, @admins', '+, !*'] as $list) {
            $this->assertSame($acl->check(str_replace(',', "\n", $list), null, false), $acl->check($list, null, false), $list);
        }
    }

    public function testACommentKeepsItsCommas(): void
    {
        $this->assertSame("# lecteurs, rédacteurs\n@admins\n*", AclService::normalizeList("# lecteurs, rédacteurs\r\n@admins, *"));
    }
}
