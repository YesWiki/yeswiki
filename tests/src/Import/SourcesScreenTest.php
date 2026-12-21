<?php

namespace YesWiki\Test\Import;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Import\Controller\SourcesController;
use YesWiki\Import\Service\DataSources;
use YesWiki\Import\Service\ImporterManager;
use YesWiki\Import\Service\SourcesOverview;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The screen where an admin adds a source and sees how it goes, and where a visitor sees where contents come from. */
class SourcesScreenTest extends YesWikiTestCase
{
    private const DOWN = ['importer' => 'Rss', 'name' => 'Blog of the test', 'url' => 'http://127.0.0.1:1/feed', 'formId' => '999991'];

    private const MAILS = ['importer' => 'Imap', 'name' => 'Mails', 'imap_server_and_folder' => '{imap.example}INBOX', 'imap_user' => 'me', 'imap_password' => 'S3cretOfTheTest', 'imap_query' => 'ALL', 'formId' => '999992'];

    /** @var list<string> */
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $id) {
            $this->service(DataSources::class)->delete($id);
        }
        $this->service(YesWikiRuntime::class)->followStoredSettings();
        $this->service(AuthenticationService::class)->logout();
        parent::tearDown();
    }

    public function testASavedSourceIsReadBackAtOnceAndTwoAlikeStayApart(): void
    {
        $first = $this->save(self::DOWN);
        $second = $this->save(['formId' => 'new'] + self::DOWN);
        $third = $this->save(['formId' => 'new'] + self::DOWN);
        $sources = $this->service(DataSources::class)->all();

        $this->assertSame(self::DOWN, $sources[$first]);
        $this->assertCount(3, array_unique([$first, $second, $third]));
        $this->assertCount(3, array_unique([self::DOWN['formId'], $sources[$second]['formId'], $sources[$third]['formId']]), 'each new form gets its own number before any exists');

        $this->service(DataSources::class)->save($first, ['name' => 'Renamed'] + self::DOWN);
        $this->assertSame('Renamed', $this->service(DataSources::class)->all()[$first]['name']);
    }

    public function testACardSaysWhyASyncFailed(): void
    {
        $id = $this->save(self::DOWN);
        $this->assertSame('never', $this->service(SourcesOverview::class)->cards()[$id]['state']);

        $this->service(ImporterManager::class)->syncByHand($id, self::DOWN);
        $card = $this->service(SourcesOverview::class)->cards()[$id];

        $this->assertSame('failed', $card['state']);
        $this->assertStringContainsString('127.0.0.1:1', $card['reason']);
        $this->assertNull($card['next'], 'no schedule was asked for');

        $this->service(DataSources::class)->delete($id);
        $this->assertSame($id, $this->save(self::DOWN));
        $this->assertSame('never', $this->service(SourcesOverview::class)->cards()[$id]['state'], 'added again, it starts afresh');
    }

    public function testAnAdminSeesTheSourcesAndNoPasswordReachesThePage(): void
    {
        $down = $this->save(self::DOWN);
        $mails = $this->save(self::MAILS);
        $this->actAsAdmin();

        $screen = $this->visit(static fn (SourcesController $controller) => $controller->index());
        $edit = $this->visit(static fn (SourcesController $controller) => $controller->edit($mails));

        $this->assertStringContainsString(self::DOWN['name'], $screen);
        $this->assertStringContainsString('data-source="' . $down . '"', $screen);
        $this->assertStringContainsString('name="address"', $screen);
        $this->assertStringContainsString('{imap.example}INBOX', $edit);
        foreach ([$screen, $edit] as $page) {
            $this->assertStringNotContainsString(self::MAILS['imap_password'], $page);
            $this->assertDoesNotMatchRegularExpression('/\b(SOURCES|IMPORTER|DASHBOARD_SOURCES)_[A-Z_]+\b/', $page, 'every label is translated');
        }
    }

    public function testAVisitorSeesNothingOfTheConfiguration(): void
    {
        $this->save(self::DOWN);
        $this->service(AuthenticationService::class)->logout();

        $screen = $this->visit(static fn (SourcesController $controller) => $controller->index());

        $this->assertStringNotContainsString(self::DOWN['name'], $screen);
        $this->assertStringNotContainsString(self::DOWN['url'], $screen);
        $this->assertStringNotContainsString('name="address"', $screen);
    }

    public function testAnUnknownSourceIsNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->visit(static fn (SourcesController $controller) => $controller->edit('no-such-source'));
    }

    /** @param array<string, mixed> $options */
    private function save(array $options): string
    {
        return $this->saved[] = $this->service(DataSources::class)->save(null, $options);
    }

    private function actAsAdmin(): void
    {
        $acl = $this->service(AclService::class);
        foreach ($this->service(UserManager::class)->getAll() as $user) {
            if ($acl->isAdmin($user['name'])) {
                $this->service(AuthenticationService::class)->login($user);

                return;
            }
        }
        $this->fail('the sources screen needs an admin to render for');
    }

    /** @param \Closure(SourcesController): \Symfony\Component\HttpFoundation\Response $screen */
    private function visit(\Closure $screen): string
    {
        $current = $this->service(CurrentRequest::class);
        $previous = $current->get();
        $current->replace(Request::create('/?dashboard/sources'));
        try {
            return (string)$screen($this->service(SourcesController::class))->getContent();
        } finally {
            $current->replace($previous);
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        return $this->getWiki()->services->get($class);
    }
}
