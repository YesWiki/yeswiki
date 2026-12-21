<?php

namespace YesWiki\Test\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Admin\Controller\AdminController;
use YesWiki\Content\Controller\MenuController;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** Every administration screen starts the same way: one title, and red kept for the confirmation of a deletion. */
class AdminScreensTest extends YesWikiTestCase
{
    private ?string $actorWas = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actorWas = $this->getWiki()->services->get(\YesWiki\Identity\Service\AuthenticationService::class)->getLoggedUserName() ?: null;
        self::actAs(self::adminName());
    }

    protected function tearDown(): void
    {
        self::actAs($this->actorWas);
        parent::tearDown();
    }

    /** @return array<string, array{class-string, string, bool}> controller, method, whether something is created from there */
    public static function screens(): array
    {
        return [
            'users' => [AdminController::class, 'users', true],
            'files' => [AdminController::class, 'files', true],
            'backups' => [AdminController::class, 'backups', true],
            'menus' => [MenuController::class, 'menus', true],
            'groups' => [AdminController::class, 'groups', false],
            'keywords' => [AdminController::class, 'keywords', false],
            'reactions' => [AdminController::class, 'reactions', false],
            'spam' => [AdminController::class, 'spam', false],
            'config' => [AdminController::class, 'config', false],
        ];
    }

    /** @param class-string $controller */
    #[DataProvider('screens')]
    public function testAScreenHasOneTitleAndItsMainActionBesideIt(string $controller, string $method, bool $creates): void
    {
        $html = (string)$this->getWiki()->services->get($controller)->$method()->getContent();
        $canvas = substr($html, (int)strpos($html, 'class="yw-screen-head"'));

        $this->assertSame(1, substr_count($canvas, '<h1'), 'one title');
        $this->assertStringContainsString('yw-dashboard__intro', $canvas, 'one sentence says what the screen is for');
        $head = substr($canvas, 0, (int)strpos($canvas, '</header>'));
        $this->assertSame($creates, str_contains($head, 'yw-btn--primary'), 'the main action is beside the title');
        $this->assertDoesNotMatchRegularExpression('/<td[^>]*>(?:(?!<\/td>).)*yw-btn--danger/s', $canvas, 'no red button in a row');
        $this->assertDoesNotMatchRegularExpression('/class="(?:[^"]* )?btn /', $canvas, 'no button of the old kind');
    }
}
