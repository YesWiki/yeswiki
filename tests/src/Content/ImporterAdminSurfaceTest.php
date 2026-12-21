<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\Depends;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Kernel\Performable\ActionRegistry;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The surfaces an admin actually reaches the importers through. */
class ImporterAdminSurfaceTest extends YesWikiTestCase
{
    public function testWikiExisting(): YesWikiRuntime
    {
        $wiki = $this->getWiki();
        $this->assertTrue($wiki->services->has(YesWikiRuntime::class));

        return $wiki->services->get(YesWikiRuntime::class);
    }

    #[Depends('testWikiExisting')]
    public function testBothActionsAreRegisteredUnderTheirStatedNames(YesWikiRuntime $wiki): void
    {
        $registry = $wiki->services->get(ActionRegistry::class);

        $this->assertTrue($registry->has('action', 'adminimporters'), '{{adminimporters}} is not an action');
        $this->assertTrue($registry->has('action', 'sync'), '{{sync}} is not an action');
    }

    #[Depends('testWikiExisting')]
    public function testTheSyncRouteIsDiscovered(YesWikiRuntime $wiki): void
    {
        $paths = [];
        foreach ($wiki->getRoutes() as $route) {
            $paths[] = $route->getPath();
        }

        $this->assertContains('/api/import/sync', $paths);
        $this->assertContains('/dashboard/sources', $paths);
        $this->assertContains('/admin/imports', $paths, 'the former screen still leads somewhere');
    }
}
