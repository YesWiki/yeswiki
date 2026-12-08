<?php

namespace YesWiki\Test\Render;

use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A section a visitor may not read never leaves the server, whatever it holds. */
class RestrictedSectionTest extends YesWikiTestCase
{
    protected function tearDown(): void
    {
        $this->getWiki()->services->get(AuthenticationService::class)->logout();
        parent::tearDown();
    }

    private function format(string $source): string
    {
        return $this->getWiki()->services->get(MarkdownFormatterService::class)->format($source);
    }

    private function signInAsAdmin(): void
    {
        $services = $this->getWiki()->services;
        $acl = $services->get(AclService::class);
        $admin = current(array_filter($services->get(UserManager::class)->getAll(), static fn ($user) => $acl->isAdmin($user['name'])));
        $this->assertNotFalse($admin, 'needs an admin on this wiki');
        $services->get(AuthenticationService::class)->login($admin);
    }

    public function testARestrictedSectionSendsNothingToAVisitor(): void
    {
        $this->getWiki()->services->get(AuthenticationService::class)->logout();

        $html = $this->format("avant\n\n{{section visibility=\"@admins\"}}\n\nsecret\n\n{{section}}\n\nimbriqué\n\n{{end elem=\"section\"}}\n\n{{end elem=\"section\"}}\n\naprès");

        $this->assertStringNotContainsString('secret', $html);
        $this->assertStringNotContainsString('imbriqué', $html);
        $this->assertStringNotContainsString('<section', $html);
        $this->assertStringNotContainsString('</section>', $html);
        $this->assertStringNotContainsString('yw-restricted', $html);
        $this->assertStringContainsString('avant', $html);
        $this->assertStringContainsString('après', $html);
    }

    public function testARestrictedSectionInsideAVisibleOneLeavesTheOuterIntact(): void
    {
        $this->getWiki()->services->get(AuthenticationService::class)->logout();

        $html = $this->format("{{section}}\n\npublic\n\n{{section visibility=\"@admins\"}}\n\nsecret\n\n{{end elem=\"section\"}}\n\nsuite\n\n{{end elem=\"section\"}}");

        $this->assertStringNotContainsString('secret', $html);
        $this->assertStringContainsString('public', $html);
        $this->assertStringContainsString('suite', $html);
        $this->assertSame(1, substr_count($html, '<section'));
        $this->assertSame(1, substr_count($html, '</section>'));
    }

    public function testAMemberOfTheGroupReadsTheSection(): void
    {
        $this->signInAsAdmin();

        $html = $this->format("{{section visibility=\"@admins\"}}\n\nsecret\n\n{{end elem=\"section\"}}");

        $this->assertStringContainsString('secret', $html);
        $this->assertSame(1, substr_count($html, '<section'));
        $this->assertSame(1, substr_count($html, '</section>'));
        $this->assertStringNotContainsString('yw-restricted', $html);
    }

    public function testTheActionsOfARestrictedSectionAreNotRenderedForTheXmlView(): void
    {
        $this->getWiki()->services->get(AuthenticationService::class)->logout();

        $xml = $this->getWiki()->services->get(MarkdownFormatterService::class)->renderActionsOnly(
            '{{button link="https://yeswiki.net" text="public"}}{{section visibility="@admins"}}{{button link="https://yeswiki.net" text="secret"}}{{end elem="section"}}'
        );

        $this->assertStringNotContainsString('secret', $xml);
        $this->assertStringContainsString('public', $xml);
        $this->assertStringNotContainsString('yw-restricted', $xml);
    }

    public function testAnInlineRestrictedSectionIsDroppedToo(): void
    {
        $this->getWiki()->services->get(AuthenticationService::class)->logout();

        $html = $this->format('avant {{section visibility="@admins"}}secret{{end elem="section"}} après');

        $this->assertStringNotContainsString('secret', $html);
        $this->assertStringContainsString('avant', $html);
        $this->assertStringContainsString('après', $html);
    }
}
