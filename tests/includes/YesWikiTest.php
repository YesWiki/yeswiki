<?php

namespace YesWiki\Test\Core;

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Wiki;

require_once 'tests/YesWikiTestCase.php';

#[CoversMethod(Wiki::class, '__construct')]
#[CoversMethod(Wiki::class, 'replaceRecursivelyIndexedArrays')]
class YesWikiTest extends YesWikiTestCase
{
    public function testInitWiki(): Wiki
    {
        $wiki = $this->getWiki();
        // services should not be empty
        $this->assertTrue(!is_null($wiki));
        $this->assertTrue($wiki->services->has(Wiki::class));

        return $wiki;
    }

    public static function configOverDefaults(): array
    {
        return [
            'an empty list empties the default list' => [['a', 'b'], [], []],
            'a shorter list replaces the default list' => [['a', 'b'], ['c'], ['c']],
            'an empty array keeps the default map' => [['x' => 1], [], ['x' => 1]],
            'a map is merged into the default map' => [['x' => 1, 'y' => 2], ['y' => 3], ['x' => 1, 'y' => 3]],
            'an empty list inside a map' => [['x' => ['a'], 'y' => 2], ['x' => []], ['x' => [], 'y' => 2]],
        ];
    }

    #[DataProvider('configOverDefaults')]
    public function testTheConfigWinsOverTheDefaultLists(array $default, array $config, array $expected)
    {
        $defaults = ['setting' => $default];
        $user = ['setting' => $config];
        $merged = array_replace_recursive($defaults, $user);

        $this->getWiki()->replaceRecursivelyIndexedArrays($merged, $user);

        $this->assertSame($expected, $merged['setting']);
    }
}
