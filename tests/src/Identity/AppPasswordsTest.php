<?php

namespace YesWiki\Test\Identity;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Api\AppSignInApiController;
use YesWiki\Identity\Service\AppPasswords;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Test\Core\YesWikiTestCase;
use YesWiki\WebDav\Api\DavApiController;
use YesWiki\WebDav\Service\ContentFiles;

require_once 'tests/YesWikiTestCase.php';

/** An app password opens the WebDAV server for one account, until it is withdrawn. */
class AppPasswordsTest extends YesWikiTestCase
{
    private const USER = 'AppPasswordsTestUser';
    private const FORM = '999944';
    private const ENTRY = 'AppPasswordsTestEntry';
    private const MAIN = 'the-main-password-1';

    private AppPasswords $passwords;

    protected function setUp(): void
    {
        parent::setUp();
        $services = $this->getWiki()->services;
        $this->passwords = $services->get(AppPasswords::class);
        $services->get(UserManager::class)->getOneByName(self::USER)
            ?: $services->get(UserManager::class)->create(self::USER, 'app-passwords@example.org', self::MAIN);
    }

    protected function tearDown(): void
    {
        foreach ($this->passwords->of(self::USER) as $password) {
            $this->passwords->revoke(self::USER, $password['id']);
        }
        $users = $this->getWiki()->services->get(UserManager::class);
        $user = $users->getOneByName(self::USER);
        if ($user !== null) {
            $users->delete($user);
        }
        parent::tearDown();
    }

    public function testItOpensItsAccountUntilRevoked(): void
    {
        $password = $this->passwords->create(self::USER, 'Portable');
        $this->assertSame(self::USER, $this->passwords->userFor(self::USER, $password));
        $this->assertNull($this->passwords->userFor(self::USER, $password . 'a'));
        $this->assertNull($this->passwords->userFor(self::adminName(), $password));
        $this->assertStringNotContainsString($password, (string)json_encode($this->passwords->of(self::USER)));

        $this->assertTrue($this->passwords->revoke(self::USER, $this->passwords->of(self::USER)[0]['id']));
        $this->assertNull($this->passwords->userFor(self::USER, $password));
    }

    public function testTheAccountsOwnPasswordIsRefused(): void
    {
        $this->assertNull($this->passwords->userFor(self::USER, self::MAIN));
    }

    public function testTheServerAsksForAPasswordThenListsTheFolders(): void
    {
        $password = $this->passwords->create(self::USER, 'Portable');

        $this->assertSame(401, $this->propfind(null)->getStatusCode());
        $this->assertSame(401, $this->propfind(self::MAIN)->getStatusCode());
        $answer = $this->propfind($password);
        $this->assertSame(207, $answer->getStatusCode());
        $this->assertStringContainsString('/api/dav/pages/', (string)$answer->getContent());
        $this->assertStringNotContainsString('.md<', (string)$answer->getContent());
    }

    public function testAnEndlessDepthListsTheFilesToo(): void
    {
        $services = $this->getWiki()->services;
        $forms = $services->get(FormManager::class);
        $forms->create(['id' => self::FORM, 'label' => 'App passwords test', 'condition' => '', 'template' => '[{"type":"texte","name":"bf_titre","label":"Titre"}]']);
        try {
            $services->get(PageManager::class)->save(self::ENTRY, ['form_id' => self::FORM, 'bf_titre' => 'A'], '', true, null, PageType::ENTRY, ['read' => '*', 'write' => '%', 'comment' => '%']);
            $services->get(ContentFiles::class)->startNewRequest();
            $answer = (string)$this->propfind($this->passwords->create(self::USER, 'Portable'), 'infinity')->getContent();
        } finally {
            $services->get(PageManager::class)->deleteOrphaned(self::ENTRY);
            $forms->delete(self::FORM);
        }

        $this->assertMatchesRegularExpression('~/api/dav/pages/[^<]+\.md<~', $answer);
        $this->assertStringContainsString('/' . self::ENTRY . '.md<', $answer);
    }

    public function testAnApplicationGetsItsOwnPasswordForTheAccounts(): void
    {
        [$status, $given] = $this->signIn(['user' => 'app-passwords@example.org', 'password' => self::MAIN, 'application' => 'Obsidian']);

        $this->assertSame([200, self::USER], [$status, $given['user'] ?? '']);
        $this->assertSame(self::USER, $this->passwords->userFor(self::USER, $given['password']));
        $this->assertSame('Obsidian', $this->passwords->of(self::USER)[0]['label']);
        $this->assertSame('', $this->getWiki()->services->get(AuthenticationService::class)->signedInName());

        $this->assertSame([200, $given], $this->signIn(['user' => self::USER, 'password' => $given['password'], 'application' => 'Obsidian']));
        $this->assertCount(1, $this->passwords->of(self::USER));
    }

    public function testAWrongPasswordOrAFormFromAnotherSiteGetsNothing(): void
    {
        $asked = ['user' => self::USER, 'password' => 'wrong', 'application' => 'Obsidian'];
        $this->assertSame(401, $this->signIn($asked)[0]);
        $this->assertSame(401, $this->signIn(['user' => 'NobodyAtAll'] + $asked)[0]);
        $this->assertSame(400, $this->signIn(['password' => self::MAIN] + $asked, 'text/plain')[0]);
        $this->assertSame([], $this->passwords->of(self::USER));
    }

    /**
     * @param array<string, string> $asked
     *
     * @return array{int, array<string, string>}
     */
    private function signIn(array $asked, string $type = 'application/json'): array
    {
        $answer = $this->answerTo(
            Request::create('/api/apps/sign-in', 'POST', [], [], [], ['CONTENT_TYPE' => $type], (string)json_encode($asked)),
            fn () => $this->getWiki()->services->get(AppSignInApiController::class)->signIn()
        );

        return [$answer->getStatusCode(), json_decode((string)$answer->getContent(), true)];
    }

    private function propfind(?string $password, string $depth = '1'): Response
    {
        $server = $password === null ? [] : ['PHP_AUTH_USER' => self::USER, 'PHP_AUTH_PW' => $password];

        return $this->answerTo(
            Request::create('/api/dav/', 'PROPFIND', [], [], [], $server + ['HTTP_DEPTH' => $depth]),
            fn () => $this->getWiki()->services->get(DavApiController::class)->serve()
        );
    }

    /** @param callable(): Response $serve */
    private function answerTo(Request $request, callable $serve): Response
    {
        $current = $this->getWiki()->services->get(CurrentRequest::class);
        $before = $current->has() ? $current->get() : null;
        $current->replace($request);
        try {
            return $serve();
        } finally {
            if ($before !== null) {
                $current->replace($before);
            }
        }
    }
}
