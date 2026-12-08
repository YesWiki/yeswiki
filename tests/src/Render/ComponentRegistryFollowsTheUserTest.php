<?php

namespace YesWiki\Test\Render;

use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Render\Component\ComponentRegistry;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The components a person is offered follow who they are now, not who asked first in this process. */
class ComponentRegistryFollowsTheUserTest extends YesWikiTestCase
{
    private const ADMIN_ONLY = 'themeselector';

    protected function tearDown(): void
    {
        $this->getWiki()->services->get(AuthenticationService::class)->logout();
        parent::tearDown();
    }

    /** @return list<string> */
    private function offered(): array
    {
        return array_map('strval', array_keys($this->getWiki()->services->get(ComponentRegistry::class)->byId()));
    }

    private function signInAsAdmin(): void
    {
        $services = $this->getWiki()->services;
        $acl = $services->get(AclService::class);
        $admin = current(array_filter($services->get(UserManager::class)->getAll(), static fn ($user) => $acl->isAdmin($user['name'])));
        $this->assertNotFalse($admin, 'needs an admin on this wiki');
        $services->get(AuthenticationService::class)->login($admin);
    }

    public function testAnAdminAfterAVisitorIsOfferedTheAdminComponents(): void
    {
        $this->getWiki()->services->get(AuthenticationService::class)->logout();
        $this->assertNotContains(self::ADMIN_ONLY, $this->offered());

        $this->signInAsAdmin();

        $this->assertContains(self::ADMIN_ONLY, $this->offered());
    }

    public function testAVisitorAfterAnAdminIsNotOfferedTheAdminComponents(): void
    {
        $this->signInAsAdmin();
        $this->assertContains(self::ADMIN_ONLY, $this->offered());

        $this->getWiki()->services->get(AuthenticationService::class)->logout();

        $this->assertNotContains(self::ADMIN_ONLY, $this->offered());
    }
}
