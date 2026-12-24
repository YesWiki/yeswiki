<?php

namespace YesWiki\Test\Render;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AppPasswords;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Performable\ActionRegistry;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Api\AppApiController;
use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Render\Service\ReadOnlyActions;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** An editor gets the wiki's actions drawn with an app password, and only those that change nothing. */
class AppApiTest extends YesWikiTestCase
{
    private const USER = 'AppApiTestUser';
    private const PAGE = 'AppApiTestPage';

    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        $services = $this->getWiki()->services;
        $users = $services->get(UserManager::class);
        $users->getOneByName(self::USER) ?: $users->create(self::USER, 'app-api@example.org', 'the-main-password-1');
        $this->password = $services->get(AppPasswords::class)->create(self::USER, 'Test');
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        foreach ($services->get(AppPasswords::class)->of(self::USER) as $password) {
            $services->get(AppPasswords::class)->revoke(self::USER, $password['id']);
        }
        $user = $services->get(UserManager::class)->getOneByName(self::USER);
        if ($user !== null) {
            $services->get(UserManager::class)->delete($user);
        }
        $services->get(PageManager::class)->deleteOrphaned(self::PAGE);
        parent::tearDown();
    }

    public function testItNeedsAnAppPassword(): void
    {
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->ask(['yeswikiversion'], 'wrong')->getStatusCode());
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->call('components', 'GET', null, 'wrong')->getStatusCode());
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->call('forms', 'GET', null, 'wrong')->getStatusCode());
        $this->assertSame(Response::HTTP_OK, $this->call('forms', 'GET')->getStatusCode());
    }

    public function testItGivesTheSettingsAFormUsesForPictures(): void
    {
        $answer = json_decode((string)$this->call('pictures', 'GET')->getContent(), true);
        $this->assertSame(['format', 'maxWidth', 'maxHeight', 'quality', 'maxSize'], array_keys($answer));
        $this->assertSame((string)$this->getWiki()->config['image-upload-format'], $answer['format']);
        $this->assertSame((int)$this->getWiki()->config['image-upload-max-width'], $answer['maxWidth']);
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->call('pictures', 'GET', null, 'wrong')->getStatusCode());
    }

    public function testItDrawsWhatOnlyShows(): void
    {
        [$version, $list, $contact, $login, $unknown] = $this->drawn(['yeswikiversion', 'entrylist id="1"', 'contact mail="a@example.org"', 'login', 'nosuchaction']);
        $this->assertStringContainsString('YesWiki', $version['html'] ?? '');
        $this->assertStringContainsString('yw-entry-list', $list['html'] ?? '');
        $this->assertStringContainsString('yw-entries.css', implode(' ', $list['styles']));
        $this->assertNull($contact);
        $this->assertNull($login);
        $this->assertNull($unknown);
    }

    public function testWhatAScriptDrawsIsLeftToTheWiki(): void
    {
        $this->assertSame([null], $this->drawn(['map id="1"']));
    }

    public function testADrawnPictureNamesItsFileInTheSyncedFolder(): void
    {
        $files = $this->getWiki()->services->get(FileManager::class);
        $file = $files->create('app-api-picture.png', 'app-api-picture.png', '', 1, 'image/png');
        try {
            $url = $this->getWiki()->services->get(UrlFormatter::class)->href('', "api/files/{$file['tag']}/download", [], false);
            $this->getWiki()->services->get(PageManager::class)->save(self::PAGE, [PageBody::CONTENT => "![vue]({$url})"], '', true);
            [$page] = $this->drawn(['include page="' . self::PAGE . '"']);
            $this->assertStringContainsString("data-yw-file=\"{$file['tag']}.png\"", $page['html'] ?? '');
        } finally {
            $files->delete((string)$file['tag']);
        }
    }

    public function testAnIncludedPageRunsNothingElse(): void
    {
        $this->getWiki()->services->get(PageManager::class)->save(self::PAGE, [PageBody::CONTENT => "Avant\n\n{{redirect page=\"PagePrincipale\"}}\n\n{{contact mail=\"a@example.org\"}}\n\nAprès"], '', true);
        [$page] = $this->drawn(['include page="' . self::PAGE . '"']);
        $this->assertStringContainsString('Avant', $page['html'] ?? '');
        $this->assertStringContainsString('Après', $page['html']);
        $this->assertStringNotContainsString('<form', $page['html']);
        $this->assertStringContainsString('<form', $this->getWiki()->services->get(MarkdownFormatterService::class)->format('{{contact mail="a@example.org"}}'));
    }

    public function testBracesHideNoOtherAction(): void
    {
        [$drawn] = $this->drawn(['yeswikiversion}} {{contact mail="a@example.org"']);
        $this->assertStringNotContainsString('<form', $drawn['html'] ?? '');
    }

    public function testItRefusesTooMuch(): void
    {
        foreach ([[], array_fill(0, AppApiController::MAX_ACTIONS + 1, 'yeswikiversion'), [['a']], [str_repeat('a', AppApiController::MAX_LENGTH + 1)]] as $actions) {
            $this->assertSame(Response::HTTP_BAD_REQUEST, $this->ask($actions)->getStatusCode());
        }
    }

    public function testItListsTheComponents(): void
    {
        $components = json_decode((string)$this->call('components', 'GET')->getContent(), true)['components'];
        $section = array_column($components, null, 'id')['section'];
        $this->assertSame(['section', true], [$section['tag'], $section['wraps']]);
        $this->assertContains('entrylist', array_column($components, 'tag'));
    }

    public function testEveryReadOnlyNameIsAnAction(): void
    {
        $this->assertSame([], array_values(array_diff(ReadOnlyActions::NAMES, $this->getWiki()->services->get(ActionRegistry::class)->names('action'))));
    }

    /**
     * @param array<mixed> $actions
     *
     * @return list<array{html: string, styles: list<string>}|null>
     */
    private function drawn(array $actions): array
    {
        return json_decode((string)$this->ask($actions)->getContent(), true)['actions'];
    }

    /** @param array<mixed> $actions */
    private function ask(array $actions, ?string $password = null): Response
    {
        return $this->call('draw', 'POST', (string)json_encode(['actions' => $actions]), $password);
    }

    private function call(string $method, string $verb, ?string $body = null, ?string $password = null): Response
    {
        $services = $this->getWiki()->services;
        $current = $services->get(CurrentRequest::class);
        $before = $current->has() ? $current->get() : null;
        $current->replace(Request::create('/', $verb, [], [], [], ['PHP_AUTH_USER' => self::USER, 'PHP_AUTH_PW' => $password ?? $this->password], $body));
        try {
            $controller = new AppApiController();
            $controller->setServices($services);

            return $controller->{$method}();
        } finally {
            if ($before !== null) {
                $current->replace($before);
            }
        }
    }
}
