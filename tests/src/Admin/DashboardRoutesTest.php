<?php

namespace YesWiki\Test\Admin;

use PHPUnit\Framework\Attributes\Depends;
use Symfony\Component\HttpFoundation\Request;
use YesWiki\Admin\Action\DashboardAction;
use YesWiki\Admin\Api\DocumentationApiController;
use YesWiki\Admin\Controller\AdminController;
use YesWiki\Admin\Controller\DashboardController;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Import\Controller\SourcesController;
use YesWiki\Kernel\Routing\ReservedTags;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\RouteProvider;
use YesWiki\Render\Service\Performer;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** Administration as routes rather than as seeded wiki pages. */
class DashboardRoutesTest extends YesWikiTestCase
{
    public function testWikiExisting(): YesWikiRuntime
    {
        $wiki = $this->getWiki();
        $this->assertTrue($wiki->services->has(YesWikiRuntime::class));

        return $wiki->services->get(YesWikiRuntime::class);
    }

    #[Depends('testWikiExisting')]
    public function testEveryAdminRouteRequiresAdmins(YesWikiRuntime $wiki): void
    {
        $adminRoutes = [];
        foreach ($wiki->services->get(RouteProvider::class)->get() as $route) {
            if (str_starts_with($route->getPath(), '/admin')) {
                $adminRoutes[$route->getPath()] = (array)$route->getOption('acl');
            }
        }

        $this->assertNotEmpty($adminRoutes, 'the admin routes must be discoverable');
        foreach ($adminRoutes as $path => $acl) {
            $this->assertContains('@admins', $acl, "{$path} must be admins-only");
        }
    }

    #[Depends('testWikiExisting')]
    public function testDashboardRoutesArePublicAndReserveTheirTags(YesWikiRuntime $wiki): void
    {
        $public = [];
        foreach ($wiki->services->get(RouteProvider::class)->get() as $route) {
            if (str_starts_with($route->getPath(), '/dashboard')) {
                $public[$route->getPath()] = (array)$route->getOption('acl');
            }
        }

        $this->assertNotEmpty($public);
        foreach ($public as $path => $acl) {
            $this->assertContains('public', $acl, "{$path} is meant to be readable by anyone");
        }

        $this->assertTrue(ReservedTags::isReserved('dashboard'));
        $this->assertTrue(ReservedTags::isReserved('Admin'), 'reserving is case-insensitive');
    }

    #[Depends('testWikiExisting')]
    public function testEveryScreenRenders(YesWikiRuntime $wiki): void
    {
        $GLOBALS['yeswikiServices'] = $wiki->services;
        $authentication = $wiki->services->get(AuthenticationService::class);
        $acl = $wiki->services->get(AclService::class);
        $admin = current(array_filter(
            $wiki->services->get(UserManager::class)->getAll(),
            fn ($u) => $acl->isAdmin($u['name'])
        ));
        $this->assertNotFalse($admin, 'the admin screens need an admin to render for');
        $authentication->login($admin);

        try {
            $dashboard = $wiki->services->get(DashboardController::class);
            $body = (string)$dashboard->index()->getContent();
            $this->assertStringContainsString('yw-dashboard__sidebar', $body, '/dashboard renders the rail');

            $sources = (string)$wiki->services->get(SourcesController::class)->index()->getContent();
            $this->assertStringContainsString('yw-dashboard__sidebar', $sources, '/dashboard/sources renders the rail');
            $this->assertStringNotContainsString('yw-source', $body, 'the sources have a screen of their own');

            $this->assertNoUntranslatedKeys($body, 'dashboard');
            $action = $wiki->services->get(Performer::class)->run('dashboard', 'action', []);
            foreach (DashboardAction::SECTIONS as $section) {
                $this->assertStringContainsString('id="dashboard-' . $section . '"', $action, "{{dashboard}} still draws the {$section} section");
                $this->assertStringNotContainsString('id="dashboard-' . $section . '"', $body, "the {$section} section has left the dashboard");
            }
            foreach (['activity', 'pageIndex', 'exports'] as $method) {
                $screen = (string)$dashboard->{$method}()->getContent();
                $this->assertStringContainsString('yw-dashboard__canvas', $screen);
                $this->assertNoUntranslatedKeys($screen, $method);
            }

            $api = (string)$wiki->services->get(DocumentationApiController::class)->getDocumentation()->getContent();
            $this->assertStringContainsString('yw-dashboard__sidebar', $api, '/api renders the rail');

            $this->assertStringContainsString('?dashboard/forms&', $body, 'a form acts on the forms screen');
            $this->assertStringNotContainsString('BAZ_menu', $body);

            $forms = (string)$dashboard->forms()->getContent();
            $this->assertStringContainsString('forms-table', $forms);
            $this->assertStringContainsString('view=formulaire&amp;action=new', $forms, 'a form is created from its own screen');
            $this->assertNoUntranslatedKeys($forms, 'dashboard/forms');

            $adminController = $wiki->services->get(AdminController::class);
            $screens = [
                'content', 'files', 'keywords',

                'layout', 'preset', 'customCss', 'customTemplates',
                'users', 'groups', 'reactions', 'spam', 'config', 'updates', 'backups', 'webhooks', 'rights',
            ];
            foreach ($screens as $method) {
                $body = (string)$adminController->{$method}()->getContent();
                $this->assertStringContainsString('yw-dashboard__canvas', $body, "admin/{$method} renders");

                $this->assertStringNotContainsString('does not exist', $body, "admin/{$method} runs its action");
                $this->assertNoUntranslatedKeys($body, "admin/{$method}");
                $this->assertFilePickerIsWiredUp($body, "admin/{$method}");
            }
        } finally {
            $authentication->logout();
            unset($GLOBALS['wiki']);
        }
    }

    /** The forms used to be drawn on the dashboard's own address, and pages and bookmarks still say so. */
    #[Depends('testWikiExisting')]
    public function testAnOldFormLinkReachesTheFormsScreen(YesWikiRuntime $wiki): void
    {
        $current = $wiki->services->get(CurrentRequest::class);
        $previous = $current->get();
        try {
            $current->replace(Request::create('/?dashboard&view=formulaire&action=modif&formid=1'));
            $this->assertStringEndsWith(
                '?dashboard/forms&view=formulaire&action=modif&formid=1',
                (string)$wiki->services->get(DashboardController::class)->index()->headers->get('Location')
            );
        } finally {
            $current->replace($previous);
        }
    }

    /** The rail groups screens by the errand that brings someone to them. */
    #[Depends('testWikiExisting')]
    public function testTheRailGroupsScreensByErrand(YesWikiRuntime $wiki): void
    {
        $GLOBALS['yeswikiServices'] = $wiki->services;
        $authentication = $wiki->services->get(AuthenticationService::class);
        $acl = $wiki->services->get(AclService::class);
        $admin = current(array_filter(
            $wiki->services->get(UserManager::class)->getAll(),
            fn ($u) => $acl->isAdmin($u['name'])
        ));
        $this->assertNotFalse($admin, 'the admin rail needs an admin to render for');

        try {
            $authentication->login($admin);
            $content = (string)$wiki->services->get(AdminController::class)->content()->getContent();
            foreach (['read_acl', 'write_acl', 'comment_acl', 'suggest_acl', 'newowner'] as $name) {
                $this->assertStringContainsString('name="' . $name . '"', $content, "the bulk dialog carries {$name}, as /acls does");
            }

            $this->assertSame([
                'dashboard/activity', 'admin/content', 'dashboard/forms', 'dashboard/lists', 'admin/files', 'admin/keywords',
                'dashboard/sources', 'dashboard/index', 'dashboard/exports', 'admin/translations', 'dashboard/trash', 'admin/aliases',
                'admin/users', 'admin/groups', 'admin/sign-in', 'dashboard/suggestions', 'admin/reactions', 'admin/spam',
                'admin/layout', 'admin/menus', 'admin/preset', 'admin/custom-css', 'admin/custom-templates', 'admin/components',
                'admin/config', 'admin/updates', 'admin/backups', 'admin/webhooks', 'admin/rights',
                'admin/health', 'admin/jobs', 'admin/logs',
            ], $this->subScreensOf($content));
            $this->assertSame([_t('DASHBOARD_ADMIN_CONTENT')], $this->openSectionsOf($content));

            $rights = (string)$wiki->services->get(AdminController::class)->rights()->getContent();
            $this->assertStringContainsString(_t('ADMIN_PERMISSIONS_HANDLERS'), html_entity_decode($rights, ENT_QUOTES));
            $this->assertSame([_t('DASHBOARD_SECTION_ADMIN')], $this->openSectionsOf($rights));

            $authentication->logout();
            $this->assertSame(
                ['dashboard/activity', 'dashboard/forms', 'dashboard/lists', 'dashboard/sources', 'dashboard/index', 'dashboard/exports'],
                $this->subScreensOf((string)$wiki->services->get(DashboardController::class)->activity()->getContent()),
                'a visitor sees what a visitor can open'
            );
        } finally {
            $authentication->logout();
            unset($GLOBALS['wiki']);
        }
    }

    /** A file-picker button needs two other things on the page, and both are easy to forget. */
    private function assertFilePickerIsWiredUp(string $body, string $screen): void
    {
        if (!str_contains($body, 'data-yw-file-picker-field')) {
            return;
        }

        $this->assertStringContainsString(
            'YesWikiFilePickerPanel',
            $body,
            "{$screen} renders a file-picker button but not the panel it opens"
            . ' -- include @core/aceditor-rails.twig'
        );
        $this->assertStringContainsString(
            'inputs/file-picker-field.js',
            $body,
            "{$screen} renders a file-picker button but not the module that binds it"
            . ' -- include_javascript javascripts/inputs/file-picker-field.js'
        );
    }

    /** A key that has no translation renders as itself, which reads as a label nobody wrote. */
    private function assertNoUntranslatedKeys(string $body, string $screen): void
    {
        preg_match_all('/>\s*([A-Z][A-Z0-9]*(?:_[A-Z0-9]+){2,})\s*</', $body, $found);

        $this->assertSame(
            [],
            array_values(array_unique($found[1])),
            "{$screen} shows what looks like an untranslated key: _t() hands back the key it "
            . 'was given when no catalogue defines it'
        );
    }

    /** @return list<string> the screens the rail lists, in its order */
    private function subScreensOf(string $page): array
    {
        preg_match_all('#[?/]((?:admin|dashboard)/[a-z-]+)["&]#', $this->railOf($page), $found);

        return $found[1];
    }

    /** @return list<string> the labels of the sections drawn open */
    private function openSectionsOf(string $page): array
    {
        preg_match_all('#<details class="yw-dashboard__section"[^>]* open>\s*<summary>(.*?)</summary>#s', $this->railOf($page), $found);

        return array_map(fn (string $summary): string => html_entity_decode(trim(strip_tags($summary)), ENT_QUOTES), $found[1]);
    }

    /**
     * The rail, cut out of the screen it was rendered in.
     */
    private function railOf(string $page): string
    {
        $from = strpos($page, 'yw-dashboard__sidebar');
        $this->assertNotFalse($from, 'the premise: this screen renders the rail');

        return substr($page, $from, (int)strpos($page, '</nav>', $from) - $from);
    }
}
