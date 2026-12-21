<?php

namespace YesWiki\Test\Admin;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use YesWiki\Admin\Controller\DashboardController;
use YesWiki\Admin\Service\DashboardData;
use YesWiki\Admin\Service\ToDo;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PageManager;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Import\Service\DataSources;
use YesWiki\Import\Service\SyncLog;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Search\Service\SearchIndexer;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The dashboard starts with what needs doing, and a visitor gets the public activity instead. */
class DashboardHomeTest extends YesWikiTestCase
{
    private const SECRET = 'DashboardHomeSecret';
    private const OPEN = 'DashboardHomeOpen';
    private const SOURCE = ['importer' => 'Rss', 'name' => 'Feed of the dashboard test', 'url' => 'http://127.0.0.1:1/feed', 'formId' => '999993'];

    private ?string $source = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::SECRET => '@admins', self::OPEN => '*'] as $tag => $readers) {
            $this->service(PageManager::class)->save($tag, [
                PageBody::CONTENT => "# Heading of {$tag} & more\n\ntext",
                PageBody::KEYWORDS => ['keyword' . strtolower($tag)],
            ], '', true);
            $this->service(AclService::class)->save($tag, 'read', $readers);
        }
        self::reindexWaitingContents($this->getWiki());
    }

    protected function tearDown(): void
    {
        if ($this->source !== null) {
            $this->service(DataSources::class)->delete($this->source);
            $this->service(YesWikiRuntime::class)->followStoredSettings();
        }
        $this->service(AuthenticationService::class)->logout();
        foreach ([self::SECRET, self::OPEN] as $tag) {
            $this->service(PageManager::class)->deleteOrphaned($tag);
            $this->service(SearchIndexer::class)->delete($tag);
        }
        parent::tearDown();
    }

    public function testAVisitorIsSentToTheActivityAndReadsNothingClosed(): void
    {
        $this->service(AuthenticationService::class)->logout();

        $this->assertStringEndsWith('?dashboard/activity', (string)$this->visit(static fn (DashboardController $screens) => $screens->index())->headers->get('Location'));

        foreach (['activity', 'pageIndex'] as $screen) {
            $page = (string)$this->visit(static fn (DashboardController $screens) => $screens->{$screen}())->getContent();
            $this->assertStringContainsString(self::OPEN, $page, $screen);
            $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $page, "{$screen} names no page the visitor may not read, nor its keywords");
            $this->assertDoesNotMatchRegularExpression('/<button[^>]* disabled/', $page);
        }
    }

    public function testChangesAreNamedByTheirTitle(): void
    {
        $this->service(AuthenticationService::class)->logout();
        $titles = array_column($this->service(DashboardData::class)->recentPages(10), 'title', 'tag');

        $this->assertSame('Heading of ' . self::OPEN . ' & more', $titles[self::OPEN] ?? null);
    }

    public function testAFailedSyncIsToDoUntilItSucceeds(): void
    {
        $this->actAsAdmin();
        $this->source = $this->service(DataSources::class)->save(null, self::SOURCE);
        $this->service(SyncLog::class)->recordRun($this->source, "a line\nThe site does not answer", true);

        $waiting = array_column($this->service(ToDo::class)->items(), 'detail', 'label');
        $label = _t('TODO_FAILED_SOURCE', ['name' => self::SOURCE['name']]);
        $this->assertSame('The site does not answer', $waiting[$label] ?? null);
        $this->assertStringContainsString($label, (string)$this->visit(static fn (DashboardController $screens) => $screens->index())->getContent());

        $this->service(SyncLog::class)->recordRun($this->source, 'done');
        $this->assertNotContains($label, array_column($this->service(ToDo::class)->items(), 'label'));
    }

    public function testATitleOpensTheEditorOnAFreeAddress(): void
    {
        $this->actAsAdmin();
        $location = (string)$this->visit(
            static fn (DashboardController $screens) => $screens->newPage(),
            '/?dashboard/new-page&title=' . rawurlencode('Dashboard')
        )->headers->get('Location');

        $this->assertMatchesRegularExpression('#\?dashboard-\d+/edit#', $location, 'a reserved name is left to its screen');
    }

    private function actAsAdmin(): void
    {
        $this->assertNotEmpty($this->service(AuthenticationService::class)->connectFirstAdmin(), 'the dashboard needs an admin to render for');
    }

    /** @param \Closure(DashboardController): Response $screen */
    private function visit(\Closure $screen, string $address = '/?dashboard'): Response
    {
        $current = $this->service(CurrentRequest::class);
        $previous = $current->get();
        $current->replace(Request::create($address));
        try {
            return $screen($this->service(DashboardController::class));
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
