<?php

namespace YesWiki\Test\Core;

use YesWiki\Init;

require_once 'tests/YesWikiTestCase.php';

/** How Init reads the page and handler from the request address. */
class YesWikiInitRouteTest extends YesWikiTestCase
{
    private array $server;
    private array $get;

    public static function setUpBeforeClass(): void
    {
        self::getWiki();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $this->get = $_GET;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_GET = $this->get;
        parent::tearDown();
    }

    /** A wiki served under a short path, such as a farm wiki named `e`, keeps that path inside its page names and handlers. */
    public function testTheWikiPathIsOnlyTakenOffTheStartOfTheAddress(): void
    {
        $this->assertSame(['PagePrincipale', 'edit'], $this->route('/e/?PagePrincipale/edit', '/e/index.php'));
        $this->assertSame(['Page', 'e'], $this->route('/e/?Page/e', '/e/index.php'));
        $this->assertSame(['PagePrincipale', 'edit'], $this->route('/?PagePrincipale/edit', '/index.php'));
    }

    private function route(string $requestUri, string $scriptName): array
    {
        $init = (new \ReflectionClass(Init::class))->newInstanceWithoutConstructor();
        $_SERVER['SCRIPT_NAME'] = $scriptName;
        $_SERVER['REQUEST_URI'] = $requestUri;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = [];
        $init->getRoute();

        return [$init->page, $init->method];
    }
}
