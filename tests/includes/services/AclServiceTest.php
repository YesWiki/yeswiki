<?php

namespace YesWiki\Test\Core\Service;

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use YesWiki\Core\Service\AclService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

#[CoversMethod(AclService::class, 'check')]
class AclServiceTest extends YesWikiTestCase
{
    public function testACLServiceExisting(): AclService
    {
        $wiki = $this->getWiki();
        $this->assertTrue($wiki->services->has(AclService::class));

        return $wiki->services->get(AclService::class);
    }

    #[Depends('testACLServiceExisting')]
    #[DataProvider('checkAclProvider')]
    public function testCheckAcl(string $acl, $expected, AclService $aclService)
    {
        $this->assertSame($expected, $aclService->check($acl));
    }

    public static function checkAclProvider()
    {
        return [
            'public' => ['*', true],
            'connected' => ['+', false],
            'admin' => ['@admins', false],
            'public after a comma' => ['@admins, *', true],
        ];
    }

    #[Depends('testACLServiceExisting')]
    #[DataProvider('checkNamedUserProvider')]
    public function testCheckNamedUser(string $acl, bool $expected, AclService $aclService)
    {
        $this->assertSame($expected, $aclService->check($acl, 'UtilisateurDeTestAcl'));
    }

    public static function checkNamedUserProvider()
    {
        return [
            'one per line' => ["Autre\nUtilisateurDeTestAcl", true],
            'joined by commas' => ['Autre,UtilisateurDeTestAcl', true],
            'commas and spaces' => ['Autre , UtilisateurDeTestAcl ', true],
            'denied after a comma' => ['*,!UtilisateurDeTestAcl', true],
            'absent' => ['Autre,Encore', false],
            'inside a comment' => ['# Autre,UtilisateurDeTestAcl', false],
        ];
    }

    #[DataProvider('normalizeListProvider')]
    public function testNormalizeList(string $list, string $expected)
    {
        $this->assertSame($expected, AclService::normalizeList($list));
    }

    public static function normalizeListProvider()
    {
        return [
            'already clean' => ["@admins\n@Etudiants", "@admins\n@Etudiants"],
            'commas' => ['@admins,@Etudiants,@Invite', "@admins\n@Etudiants\n@Invite"],
            'commas and spaces' => ['@admins, %', "@admins\n%"],
            'mixed with lines' => ["@admins, @redac\r\n+", "@admins\n@redac\n+"],
            'empty entries' => [" , @admins,,\n\n", '@admins'],
            'comment kept whole' => ["# lecture, ecriture\n@a,@b", "# lecture, ecriture\n@a\n@b"],
            'negation' => ['!@a, @b', "!@a\n@b"],
        ];
    }
}
