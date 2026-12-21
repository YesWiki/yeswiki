<?php

namespace YesWiki\Test\Import;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Scheduler\Generator\MessageContext;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\ListManager;
use YesWiki\Core\ApiResponse;
use YesWiki\Files\Service\Storage;
use YesWiki\Import\Api\ImportApiController;
use YesWiki\Import\Command\ImporterCommand;
use YesWiki\Import\Message\SyncDataSource;
use YesWiki\Import\Message\SyncDataSourceHandler;
use YesWiki\Import\Scheduler\ImportSchedule;
use YesWiki\Import\Service\Importer;
use YesWiki\Import\Service\ImporterManager;
use YesWiki\Import\Service\RssImporter;
use YesWiki\Import\Service\SyncLog;
use YesWiki\Import\Service\YesWikiListImporter;
use YesWiki\Import\Service\YesWikiToYesWikiImporter;
use YesWiki\Kernel\Queue\ProvidesSchedule;
use YesWiki\Kernel\Queue\RetryPolicy;
use YesWiki\Kernel\Queue\ScheduledTask;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Test\Core\YesWikiTestCase;
use YesWiki\Test\Kernel\QueueTestKit;

require_once 'tests/YesWikiTestCase.php';
require_once 'tests/src/Kernel/QueueTestKit.php';
require_once 'tests/src/Import/FixedDataSources.php';

/**
 * The automatic import of data sources is a scheduled task, one per source flagged `syncOnMaintenance` (ADR-0030).
 *
 * The state files live in a throw-away directory, the importer is a stub that succeeds or fails
 * as each test needs, and the clock is the test's: it starts at the real time, since the
 * `.log` that `recordRun()` writes is stamped by the file system.
 */
#[CoversClass(SyncDataSource::class)]
#[CoversClass(SyncDataSourceHandler::class)]
#[CoversClass(ImportSchedule::class)]
#[CoversClass(SyncLog::class)]
class SyncDataSourceTest extends YesWikiTestCase
{
    private const SOURCES = [
        'every_time' => ['importer' => 'Rss', 'syncOnMaintenance' => true],
        'once_a_day' => ['importer' => 'Rss', 'syncOnMaintenance' => true, 'syncIntervalInMin' => 1440],
        'on_demand' => ['importer' => 'Rss'],
    ];

    private string $root;
    private Storage $storage;
    private MockClock $clock;
    private ?QueueTestKit $kit = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->getWiki();
        $this->root = sys_get_temp_dir() . '/yeswiki-sync-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        $this->storage = Storage::rootedAt($this->root);
        $this->clock = new MockClock(new \DateTimeImmutable('now'));
    }

    protected function tearDown(): void
    {
        $this->kit?->dispose();
        $this->storage->deleteDirectory('cache/importer');
        @rmdir($this->root . '/cache');
        @rmdir($this->root);
    }

    public function testOnlySourcesFlaggedSyncOnMaintenanceAreScheduled(): void
    {
        $plan = $this->plan($this->schedule(self::SOURCES));

        $this->assertSame(['sync-every_time', 'sync-once_a_day'], array_keys($plan));
        $this->assertEquals(new SyncDataSource('every_time'), $plan['sync-every_time']['message']);
        $this->assertEquals(new SyncDataSource('once_a_day'), $plan['sync-once_a_day']['message']);
        $this->assertSame([], $this->schedule([])->recurringMessages());
    }

    /** The housekeeping pass ran every half hour and a source with no interval of its own went at each pass. */
    public function testTheIntervalIsTheSourcesOwnButNeverUnderHalfAnHour(): void
    {
        $plan = $this->plan($this->schedule(self::SOURCES + [
            'quick' => ['importer' => 'Rss', 'syncOnMaintenance' => true, 'syncIntervalInMin' => 5],
            'weekly' => ['importer' => 'Rss', 'syncOnMaintenance' => true, 'syncIntervalInMin' => '10080'],
        ]));

        $this->assertSame(1800, $plan['sync-every_time']['every']);
        $this->assertSame(86400, $plan['sync-once_a_day']['every']);
        $this->assertSame(1800, $plan['sync-quick']['every'], 'five minutes is under what the queue ticks for');
        $this->assertSame(604800, $plan['sync-weekly']['every']);
    }

    /** An interval that is not a positive number of minutes is the minimum, not a crash or a tight loop. */
    public function testAnIntervalThatMakesNoSenseIsTheMinimum(): void
    {
        $plan = $this->plan($this->schedule([
            'words' => ['importer' => 'Rss', 'syncOnMaintenance' => true, 'syncIntervalInMin' => 'abc'],
            'negative' => ['importer' => 'Rss', 'syncOnMaintenance' => true, 'syncIntervalInMin' => -5],
        ]));

        $this->assertSame(1800, $plan['sync-words']['every']);
        $this->assertSame(1800, $plan['sync-negative']['every']);
    }

    public function testDataSourcesThatAreNotAListScheduleNothing(): void
    {
        $this->assertSame([], $this->schedule('x')->recurringMessages());
    }

    /** No state of its own: a source syncs its interval after the queue last synced it, or first saw it, whatever its log says. */
    public function testASourceSyncsItsIntervalAfterItsLastSync(): void
    {
        $this->clock->modify('2026-11-03 10:00:00');
        $this->storage->storeDerived('cache/importer/once_a_day.log', 'done');
        $this->touchLog('once_a_day', '-23 hours');
        $tick = $this->ticker($this->schedule(self::SOURCES));

        $this->assertSame([], $tick(), 'the tick that first sees them runs nothing');
        $this->clock->sleep(29 * 60);
        $this->assertSame([], $tick(), 'neither source before its interval is up');
        $this->clock->sleep(2 * 60);
        $this->assertSame(['sync-every_time'], $tick(), 'half an hour after it was first seen, a minute late');
        $this->clock->sleep(29 * 60);
        $this->assertSame([], $tick(), 'not on the hour');
        $this->clock->sleep(60);
        $this->assertSame(['sync-every_time'], $tick(), 'half an hour after the late run');

        $aDayAfter = new \DateTimeImmutable('2026-11-04 10:00:00');
        $this->clock->sleep($aDayAfter->getTimestamp() - $this->clock->now()->getTimestamp() - 1);
        $this->assertSame(['sync-every_time'], $tick(), 'synced 23 hours before it was first seen, the once-a-day source still waits a day after that');
        $this->clock->sleep(1);
        $this->assertSame(['sync-once_a_day'], $tick(), 'a day after it was first seen');
    }

    public function testAVeryLongSourceIdStillMakesATaskId(): void
    {
        $long = str_repeat('x', 200);
        $task = new SyncDataSource($long);

        $this->assertLessThanOrEqual(ScheduledTask::MAX_ID_LENGTH, strlen($task->taskId()));
        $this->assertStringStartsWith('sync-', $task->taskId());
        $this->assertSame($task->taskId(), (new SyncDataSource($long))->taskId(), 'stable');
        $this->assertNotSame($task->taskId(), (new SyncDataSource($long . 'y'))->taskId(), 'two long ids stay apart');

        $plan = $this->plan($this->schedule(['every_time' => self::SOURCES['every_time'], $long => ['importer' => 'Rss', 'syncOnMaintenance' => true]]));
        $this->assertCount(2, $plan, 'a long source is scheduled like any other');
    }

    public function testTheTaskIsNamedAfterItsSourceInTheTranslationsOfTheWiki(): void
    {
        $label = (new SyncDataSource('feed_1'))->label();

        $this->assertStringContainsString('feed_1', $label);
        $this->assertStringNotContainsString('IMPORTER_TASK_SYNC', $label, 'it has a translation');
        $this->assertSame('sync-feed_1', (new SyncDataSource('feed_1'))->taskId());
        $this->assertInstanceOf(ScheduledTask::class, new SyncDataSource('feed_1'));
    }

    public function testASuccessfulSyncIsRecordedForTheSourcesScreen(): void
    {
        $handler = $this->handler($this->importer(static function (): string {
            echo "Entrée \"Fête\" mise à jour.\n";

            return 'Source "every_time" synchronisée avec succès.';
        }));

        $handler(new SyncDataSource('every_time'));

        $last = $this->syncLog()->getLastSync('every_time');
        $this->assertNotNull($last);
        $this->assertStringContainsString('Fête', $last['output'], 'what the importer printed');
        $this->assertStringContainsString('synchronisée avec succès', $last['output']);
        $this->assertFalse($last['failed']);
        $this->assertEqualsWithDelta(time(), $last['time'], 5);
    }

    public function testAFailedSyncIsRecordedForTheSourcesScreenAndRethrown(): void
    {
        $handler = $this->handler($this->importer(static function (): string {
            echo "Lecture du flux\n";

            throw new \RuntimeException('feed unreachable (en 0.01s)');
        }));
        $level = ob_get_level();

        try {
            $handler(new SyncDataSource('every_time'));
            $this->fail('a sync that failed must say so to the queue');
        } catch (\RuntimeException $failed) {
            $this->assertSame('feed unreachable (en 0.01s)', $failed->getMessage());
        }

        $this->assertSame($level, ob_get_level(), 'the capture of what the importer prints is closed');
        $last = $this->syncLog()->getLastSync('every_time');
        $this->assertNotNull($last, 'the sources screen shows the failure');
        $this->assertTrue($last['failed']);
        $this->assertStringContainsString('Lecture du flux', $last['output']);
        $this->assertStringContainsString('feed unreachable', $last['output']);
        $this->assertNull($this->syncLog()->getLastSync('once_a_day'), 'one log per source');
    }

    public function testASourceRemovedWhileItsSyncWaitedIsSkippedWithoutFailing(): void
    {
        $clock = new MockClock(new \DateTimeImmutable('2026-11-03 10:00:00'));
        $handler = $this->handler($this->importer(static fn (): string => 'never'));
        $this->kit = new QueueTestKit([SyncDataSource::class => static fn (SyncDataSource $message) => $handler($message)], $clock);

        $queued = $this->kit->bus->dispatch(new SyncDataSource('gone'))->last(TransportMessageIdStamp::class);
        $this->assertNotNull($queued);
        $this->kit->consumer->handleById((int)$queued->getId());

        $this->assertSame(0, $this->kit->statistics->failedCount());
        $this->assertSame(0, $this->kit->statistics->pendingCount());
        $this->assertNull($this->syncLog()->getLastSync('gone'), 'nothing was synced, nothing is recorded');
    }

    /** A sync is idempotent, so the default retry applies: the first failure waits, the second attempt succeeds and the sources screen shows the success. */
    public function testAFailedSyncIsRetriedThenSucceeds(): void
    {
        $attempts = 0;
        $handler = $this->handler($this->importer(static function () use (&$attempts): string {
            if (++$attempts === 1) {
                throw new \RuntimeException('feed unreachable');
            }

            return 'synced on the second try';
        }));
        $clock = new MockClock(new \DateTimeImmutable('2026-11-03 10:00:00'));
        $this->kit = new QueueTestKit([SyncDataSource::class => static fn (SyncDataSource $message) => $handler($message)], $clock);
        $this->assertNotContains(RetryPolicy::class, class_implements(SyncDataSource::class), 'no retry policy of its own: the queue\'s default applies');

        $queued = $this->kit->bus->dispatch(new SyncDataSource('every_time'))->last(TransportMessageIdStamp::class);
        $this->assertNotNull($queued);
        $this->kit->consumer->handleById((int)$queued->getId());

        $this->assertSame(1, $attempts);
        $this->assertSame(1, $this->kit->statistics->pendingCount(), 'waits for its retry');
        $this->assertSame(0, $this->kit->statistics->failedCount());
        $this->assertStringContainsString('feed unreachable', $this->syncLog()->getLastSync('every_time')['output'] ?? '');

        $clock->sleep(3600);
        $waiting = $this->kit->waiting();
        $this->assertCount(1, $waiting);
        $this->kit->consumer->handleById((int)$waiting[0]->last(TransportMessageIdStamp::class)?->getId());

        $this->assertSame(2, $attempts);
        $this->assertSame(0, $this->kit->statistics->pendingCount());
        $this->assertSame(0, $this->kit->statistics->failedCount());
        $output = $this->syncLog()->getLastSync('every_time')['output'] ?? '';
        $this->assertStringContainsString('synced on the second try', $output);
        $this->assertStringNotContainsString('feed unreachable', $output);
    }

    public function testTheApiRouteStillAnswersWithTheErrorText(): void
    {
        $failing = $this->importer(static function (string $id): string {
            if ($id === 'broken') {
                throw new \RuntimeException('feed unreachable (en 0.01s)');
            }

            return "Source \"{$id}\" synchronisée avec succès. (en 0.01s)";
        });
        $sources = ['good' => ['importer' => 'Rss'], 'broken' => ['importer' => 'Rss']];

        $response = $this->callApi($failing, $sources, 'a-secret', 'a-secret');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['good' => 'Source "good" synchronisée avec succès. (en 0.01s)', 'broken' => 'feed unreachable (en 0.01s)'],
            json_decode((string)$response->getContent(), true),
            'a source that failed does not stop the others, and the text is what the route always answered'
        );
        $this->assertStringContainsString('feed unreachable', $this->syncLog()->getLastSync('broken')['output'] ?? '');
        $this->assertStringContainsString('synchronisée', $this->syncLog()->getLastSync('good')['output'] ?? '');
    }

    public function testTheApiRouteStillRefusesWithoutTheSecret(): void
    {
        $this->assertSame(401, $this->callApi($this->importer(static fn (): string => 'never'), self::SOURCES, 'a-secret', 'wrong')->getStatusCode());
    }

    /** The source is told apart from "the importer is unknown": that one is a message too, and the route shows it. */
    public function testAnUnknownImporterThrowsWithTheMessageItAlwaysHad(): void
    {
        $manager = $this->getWiki()->services->get(ImporterManager::class);

        try {
            $manager->syncSource('nothing', ['importer' => 'DoesNotExist']);
            $this->fail('an unknown importer is a failure');
        } catch (\RuntimeException $failed) {
            $this->assertSame('Importer DoesNotExist not found', $failed->getMessage());
        }
    }

    /** A failing import is rethrown with its own message, how long it took, and the original exception behind. */
    public function testAFailingImportKeepsItsMessageAndAddsHowLongItTook(): void
    {
        $manager = $this->managerOfFailingImporter();
        $boom = new \Exception('boom');
        FailingImporter::$failure = $boom;

        try {
            $manager->syncSource('nothing', ['importer' => 'Failing']);
            $this->fail('an import that failed must throw');
        } catch (\RuntimeException $failed) {
            $this->assertMatchesRegularExpression('/^boom .*\d+\.\d{2}s/', $failed->getMessage(), 'the importer\'s message, then the elapsed time');
            $this->assertSame($boom, $failed->getPrevious());
        }
    }

    /** @return array<string, array{0: class-string<RssImporter|YesWikiListImporter|YesWikiToYesWikiImporter>}> */
    public static function remoteImporters(): array
    {
        return [
            'a feed' => [RssImporter::class],
            'a list' => [YesWikiListImporter::class],
            'a form' => [YesWikiToYesWikiImporter::class],
        ];
    }

    /**
     * A remote site that is down must not read as one that emptied itself: a mirror would delete every entry.
     *
     * @param class-string<RssImporter|YesWikiListImporter|YesWikiToYesWikiImporter> $class
     */
    #[DataProvider('remoteImporters')]
    public function testASourceThatCannotBeReachedIsAFailure(string $class): void
    {
        $services = $this->getWiki()->services;
        $params = new ParameterBag(['dataSources' => ['down' => [
            'url' => 'http://127.0.0.1:1/?api/forms/7/entries',
            'listId' => 'ListeNeverWritten',
            'formId' => '999999',
            'syncMode' => 'source_of_truth',
        ]]]);
        $importer = new $class('down', $params, $services, $services->get(EntryManager::class), $services->get(ImporterManager::class), $services->get(FormManager::class), $services->get(ListManager::class));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('127.0.0.1:1');
        ob_start();
        try {
            $importer->getData();
        } finally {
            ob_end_clean();
        }
    }

    /** `importer:sync` prints each source's log, a failed one included, and still ends well. */
    public function testTheCommandPrintsTheLogOfAFailedSyncAndEndsWell(): void
    {
        $manager = new class($this->syncLog()) extends ImporterManager {
            public function __construct(SyncLog $log)
            {
                $this->services = new ServiceLocator([SyncLog::class => static fn (): SyncLog => $log]);
            }

            public function getAvailableImporters(): array
            {
                return ['Rss' => FailingImporter::class];
            }

            public function syncSource(string $source, array $sourceOptions, bool $wipe = false): string
            {
                echo "reading the feed\n";

                throw new \RuntimeException('feed unreachable');
            }
        };
        $services = new ServiceLocator([
            ParameterBagInterface::class => static fn () => new ParameterBag(['dataSources' => ['every_time' => self::SOURCES['every_time']]]),
            ImporterManager::class => static fn (): ImporterManager => $manager,
        ]);
        $tester = new CommandTester(new ImporterCommand($services));

        $status = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertStringContainsString('Importing source "every_time"', $tester->getDisplay());
        $this->assertStringContainsString('reading the feed', $tester->getDisplay());
        $this->assertStringContainsString('feed unreachable', $tester->getDisplay());
        $this->assertStringContainsString('feed unreachable', $this->syncLog()->getLastSync('every_time')['output'] ?? '', 'and the run is kept for the sources screen');
    }

    private function managerOfFailingImporter(): ImporterManager
    {
        return new class($this->getWiki()->services) extends ImporterManager {
            public function __construct(\Psr\Container\ContainerInterface $services)
            {
                $this->services = $services;
                $this->params = new ParameterBag();
                $this->entryManager = $services->get(EntryManager::class);
                $this->formManager = $services->get(FormManager::class);
                $this->listManager = $services->get(ListManager::class);
            }

            public function getAvailableImporters(): array
            {
                return ['Failing' => FailingImporter::class];
            }
        };
    }

    /**
     * @param array<string, array<string, mixed>> $sources
     */
    private function callApi(ImporterManager $importer, array $sources, string $secret, string $sent): ApiResponse
    {
        $request = Request::create('/api/import/sync', 'GET');
        $request->headers->set('secret', $sent);
        $currentRequest = new CurrentRequest();
        $currentRequest->replace($request);

        $controller = new ImportApiController();
        $controller->setServices(new ServiceLocator([
            ParameterBagInterface::class => static fn () => new ParameterBag(['sync_secret' => $secret, 'dataSources' => $sources]),
            CurrentRequest::class => static fn (): CurrentRequest => $currentRequest,
            ImporterManager::class => static fn (): ImporterManager => $importer,
        ]));

        return $controller->sync();
    }

    /**
     * An importer manager whose syncSource() is the given closure: it returns the text of a success, or throws as the real one does.
     *
     * @param \Closure(string): string $sync
     */
    private function importer(\Closure $sync): ImporterManager
    {
        return new class($sync, $this->syncLog()) extends ImporterManager {
            /** @param \Closure(string): string $sync */
            public function __construct(private readonly \Closure $sync, SyncLog $log)
            {
                // Where syncByHand() keeps the run, as the real one finds it in the container.
                $this->services = new ServiceLocator([SyncLog::class => static fn (): SyncLog => $log]);
            }

            public function syncSource(string $source, array $sourceOptions, bool $wipe = false): string
            {
                return ($this->sync)($source);
            }
        };
    }

    private function handler(ImporterManager $importer): SyncDataSourceHandler
    {
        return new SyncDataSourceHandler(new FixedDataSources(self::SOURCES), $importer, $this->syncLog());
    }

    private function syncLog(): SyncLog
    {
        return new SyncLog(new ParameterBag(), $this->storage);
    }

    /**
     * @param array<string, array<string, mixed>>|string $sources
     */
    private function schedule(array|string $sources): ImportSchedule
    {
        return new ImportSchedule(new ParameterBag(['dataSources' => $sources]));
    }

    /** Pretend the source's last run happened at that time, relative to the test's clock. */
    private function touchLog(string $source, string $relative): void
    {
        touch($this->root . '/cache/importer/' . $source . '.log', $this->clock->now()->modify($relative)->getTimestamp());
    }

    /**
     * One tick of the kit's Scheduler over that provider, on the test's clock: the ids of the tasks that come due.
     *
     * @return \Closure(): list<string>
     */
    private function ticker(ProvidesSchedule $provider): \Closure
    {
        $this->kit = new QueueTestKit(clock: $this->clock, schedule: $provider);

        return $this->kit->tick(...);
    }

    /**
     * What a schedule declares: per task id, its message, the first run after the test's now and the gap between runs.
     *
     * @return array<string, array{message: SyncDataSource, first: \DateTimeImmutable, every: int}>
     */
    private function plan(ImportSchedule $schedule): array
    {
        $now = $this->clock->now();
        $plan = [];
        foreach ($schedule->recurringMessages() as $recurring) {
            $trigger = $recurring->getTrigger();
            $first = $trigger->getNextRunDate($now);
            $this->assertNotNull($first);
            $second = $trigger->getNextRunDate($first);
            $this->assertNotNull($second);
            foreach ($recurring->getMessages(new MessageContext('test', $recurring->getId(), $trigger, $now)) as $message) {
                $this->assertInstanceOf(SyncDataSource::class, $message);
                $plan[$message->taskId()] = [
                    'message' => $message,
                    'first' => $first,
                    'every' => $second->getTimestamp() - $first->getTimestamp(),
                ];
            }
        }

        return $plan;
    }
}

/** An importer whose download fails with whatever the test set. */
final class FailingImporter extends Importer
{
    public static ?\Throwable $failure = null;

    /** The manager hands it what any importer gets; it needs none of it. */
    public function __construct()
    {
    }

    public function getData(): mixed
    {
        throw self::$failure ?? new \LogicException('no failure set');
    }
}
