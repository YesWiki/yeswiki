<?php

namespace YesWiki\Test\Render;

use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Component\Category;
use YesWiki\Render\Component\ComponentRegistry;
use YesWiki\Render\Component\HiddenComponents;
use YesWiki\Render\Entity\Presentation;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The lists of contents sit in a gallery by family, the wiki's own life has its category, and Administration holds only admin tools. */
class PaletteFamiliesTest extends YesWikiTestCase
{
    protected function tearDown(): void
    {
        $this->getWiki()->services->get(AuthenticationService::class)->logout();
        parent::tearDown();
    }

    private function registry(): ComponentRegistry
    {
        return $this->getWiki()->services->get(ComponentRegistry::class);
    }

    private function signInAsAdmin(): void
    {
        $services = $this->getWiki()->services;
        $acl = $services->get(AclService::class);
        $admin = current(array_filter($services->get(UserManager::class)->getAll(), static fn ($user) => $acl->isAdmin($user['name'])));
        $this->assertNotFalse($admin, 'needs an admin on this wiki');
        $services->get(AuthenticationService::class)->login($admin);
    }

    /** @return array<string, list<string>> family => component ids */
    private function gallery(): array
    {
        $families = [];
        foreach ($this->registry()->gallery() as $family) {
            $families[$family['id']] = array_column($family['components'], 'id');
        }

        return $families;
    }

    public function testTheGalleryGroupsTheListsByFamilyInItsOrder(): void
    {
        $gallery = $this->gallery();

        $this->assertSame(
            array_values(array_intersect(Presentation::GALLERY_ORDER, array_keys($gallery))),
            array_keys($gallery)
        );
        $this->assertContains('presentation-list', $gallery['list']);
        $this->assertContains('presentation-card', $gallery['card']);
        $this->assertContains('presentation-table', $gallery['table']);
        $this->assertContains('presentation-timeline', $gallery['calendar']);
        $this->assertContains('bazarcalendar', $gallery['calendar']);
        $this->assertContains('entrymap', $gallery['map']);
        $this->assertContains('list-template-print-cartels', $gallery['print']);
        $this->assertNotContains('entrylist', array_merge(...array_values($gallery)), 'a component that is not offered stays out of the gallery');
    }

    public function testTheWikisLifeHasItsOwnCategory(): void
    {
        $byId = $this->registry()->byId();

        foreach (['recentchanges', 'recentcomments', 'pageindex', 'pageonlyindex', 'mypages', 'mychanges', 'listusers', 'userreactions', 'adminreactions'] as $id) {
            $this->assertSame(Category::WikiLife->value, $byId[$id]['category'], "{$id} is not in Vie du wiki");
        }
    }

    public function testAHiddenComponentLeavesThePaletteButStaysEditable(): void
    {
        $hidden = $this->getWiki()->services->get(HiddenComponents::class);
        $before = $hidden->ids();
        try {
            $hidden->store(['tabs', 'entrymap']);

            $palette = array_merge(...array_map(static fn (array $g) => array_column($g['components'], 'id'), $this->registry()->palette()));
            $this->assertNotContains('tabs', $palette);
            $this->assertNotContains('entrymap', array_merge(...array_values($this->gallery())));
            $this->assertArrayHasKey('tabs', $this->registry()->byId(), 'a page that holds one still opens it in the rail');

            $withHidden = array_merge(...array_map(static fn (array $g) => array_column($g['components'], 'id'), $this->registry()->palette(true)));
            $this->assertContains('tabs', $withHidden);
        } finally {
            $hidden->store($before);
        }
    }

    public function testTheMinimalSettingKeepsTheEssentialsAndEveryAdminTool(): void
    {
        $hidden = HiddenComponents::minimal([
            'section' => 'writing',
            'label' => 'writing',
            'presentation-card' => 'lists',
            'list-template-print-cartels' => 'lists',
            'reactions' => 'forms',
            'mypages' => 'wikilife',
            'themeselector' => 'admin',
        ]);

        $this->assertSame(['label', 'list-template-print-cartels', 'mypages'], $hidden);
    }

    public function testAdministrationHoldsOnlyAdminTools(): void
    {
        $visitor = array_column($this->registry()->palette(), 'id');
        $this->assertNotContains(Category::Admin->value, $visitor, 'a visitor is offered something under Administration');

        $this->signInAsAdmin();
        $admin = array_column($this->registry()->palette(), null, 'id');
        $this->assertArrayHasKey(Category::Admin->value, $admin);
        $this->assertContains('themeselector', array_column($admin[Category::Admin->value]['components'], 'id'));
    }
}
