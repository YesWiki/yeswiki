<?php

namespace YesWiki\Test\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Scheduler\Generator\MessageContext;
use YesWiki\Admin\Message\PurgeRevisions;
use YesWiki\Admin\Message\PurgeRevisionsHandler;
use YesWiki\Admin\Message\PurgeTrash;
use YesWiki\Admin\Scheduler\AdminSchedule;
use YesWiki\Admin\Service\ArchiveSchedule;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Message\PurgeActivationKeys;
use YesWiki\Identity\Message\PurgeActivationKeysHandler;
use YesWiki\Identity\Message\PurgeBotGuard;
use YesWiki\Identity\Message\PurgeBotGuardHandler;
use YesWiki\Identity\Message\PurgeRecoveryKeys;
use YesWiki\Identity\Message\PurgeRecoveryKeysHandler;
use YesWiki\Identity\Message\PurgeSessions;
use YesWiki\Identity\Scheduler\IdentitySchedule;
use YesWiki\Identity\Service\AccountActivationService;
use YesWiki\Identity\Service\BotGuard;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Message\PruneJournal;
use YesWiki\Kernel\Queue\ProvidesSchedule;
use YesWiki\Kernel\Queue\ScheduledTask;
use YesWiki\Kernel\Scheduler\KernelSchedule;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\Queue\QueueScheduleTicker;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Test\Core\YesWikiTestCase;
use YesWiki\Test\Kernel\QueueTestKit;

require_once 'tests/YesWikiTestCase.php';
require_once 'tests/src/Kernel/QueueTestKit.php';

/**
 * Each step of the old housekeeping sweep is a scheduled task of its own (ADR-0030, "The per-module tasks").
 *
 * The schedules are the wiki's own services, ticked by the kit's Scheduler; the
 * queue is the kit's; the revisions live in a throw-away SQLite file.
 */
#[CoversClass(KernelSchedule::class)]
#[CoversClass(IdentitySchedule::class)]
#[CoversClass(AdminSchedule::class)]
#[CoversClass(PurgeRevisionsHandler::class)]
#[CoversClass(PurgeRecoveryKeysHandler::class)]
#[CoversClass(PurgeActivationKeysHandler::class)]
#[CoversClass(PurgeBotGuardHandler::class)]
class MaintenanceTasksTest extends YesWikiTestCase
{
    private const NOW = '2026-10-23 12:00:00';

    private const STEPS = ['revisions', 'journal', 'recovery-keys', 'activation-keys', 'bot-guard', 'sessions', 'share-links'];

    private const NOT_HOUSEKEEPING = ['queue-prune', ArchiveSchedule::TASK_ID, PurgeTrash::TASK_ID];

    private ?QueueTestKit $kit = null;
    private ?string $file = null;

    protected function tearDown(): void
    {
        $this->kit?->dispose();
        if ($this->file !== null) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($this->file . $suffix);
            }
        }
    }

    public function testEveryStepIsItsOwnTask(): void
    {
        $plan = $this->plan($this->housekeeping());

        $this->assertEqualsCanonicalizing(self::STEPS, array_keys($plan));
        foreach ($plan as $taskId => $task) {
            $this->assertStringNotContainsString('MAINTENANCE_TASK_', $task['message']->label(), "{$taskId} has a translated label");
        }
        $this->assertInstanceOf(PurgeRevisions::class, $plan['revisions']['message']);
        $this->assertInstanceOf(PruneJournal::class, $plan['journal']['message']);
        $this->assertInstanceOf(PurgeRecoveryKeys::class, $plan['recovery-keys']['message']);
        $this->assertInstanceOf(PurgeActivationKeys::class, $plan['activation-keys']['message']);
        $this->assertInstanceOf(PurgeBotGuard::class, $plan['bot-guard']['message']);
        $this->assertInstanceOf(PurgeSessions::class, $plan['sessions']['message']);
    }

    /** A wiki that was not consumed for a day runs each step once when it is, not forty-eight times. */
    public function testAStepThatCameDueWhileNobodyConsumedRunsOnce(): void
    {
        $clock = new MockClock(new \DateTimeImmutable(self::NOW));
        $tick = $this->ticker($this->housekeeping(), $clock);

        $this->assertSame([], $tick(), 'the schedule starts now');
        $clock->sleep(29 * 60);
        $this->assertSame([], $tick(), 'nothing is due inside the interval');
        $clock->sleep(2 * 60);
        $this->assertEqualsCanonicalizing(self::STEPS, $tick(), 'every step is due at the first interval');
        $this->assertSame([], $tick(), 'and not twice');
        $clock->sleep(24 * 3600);
        $this->assertEqualsCanonicalizing(self::STEPS, $tick(), 'a day later: the missed runs are one');
    }

    public function testTheSchedulesOfTheStepsAreDeclaredToTheTicker(): void
    {
        $declared = array_column($this->getWiki()->services->get(QueueScheduleTicker::class)->tasks(), 'taskId');
        foreach (self::STEPS as $step) {
            $this->assertContains($step, $declared, "the ticker finds the schedule of {$step} by its tag");
        }
    }

    /**
     * The three purge handlers only delegate, so what must hold is that each one calls
     * its own service (the purges themselves are tested with the services).
     */
    public function testEachPurgeHandlerCallsItsOwnPurge(): void
    {
        $users = $this->createMock(UserManager::class);
        $users->expects($this->once())->method('purgeExpiredPasswordRecoveryKeys');
        (new PurgeRecoveryKeysHandler($users))(new PurgeRecoveryKeys());

        $activation = $this->createMock(AccountActivationService::class);
        $activation->expects($this->once())->method('purgeExpiredActivationKeys');
        (new PurgeActivationKeysHandler($activation))(new PurgeActivationKeys());

        $botGuard = $this->createMock(BotGuard::class);
        $botGuard->expects($this->once())->method('purge');
        (new PurgeBotGuardHandler($botGuard))(new PurgeBotGuard());
    }

    public function testRevisionsAreNotPurgedWhileHibernated(): void
    {
        $db = $this->wikiDatabase();
        $this->revisions($db, 'OldPage', ['2020-01-01 10:00:00', '2020-02-01 10:00:00', '2020-03-01 10:00:00']);

        $this->purge($db, days: 30, hibernated: true);
        $this->assertSame(3, $this->countRevisions($db), 'a hibernated wiki (an archive, an update) is read-only');

        $this->purge($db, days: 30, hibernated: false);
        $this->assertSame(2, $this->countRevisions($db), 'awake: the oldest of the revisions from before the window goes, the newest of them and the current version stay');
        $this->assertSame(['2020-02-01 10:00:00', '2020-03-01 10:00:00'], array_column($db->loadAll('SELECT time FROM ' . $db->prefixTable('pages') . ' ORDER BY time'), 'time'));
    }

    public function testRevisionsAreKeptWhenTheWikiDoesNotPurge(): void
    {
        $db = $this->wikiDatabase();
        $this->revisions($db, 'OldPage', ['2020-01-01 10:00:00', '2020-02-01 10:00:00']);

        $this->purge($db, days: 0, hibernated: false);

        $this->assertSame(2, $this->countRevisions($db));
    }

    /** The window: a revision inside it, and the newest outside it, are the two that stay. */
    public function testRevisionsInsideTheWindowAndTheNewestOutsideStay(): void
    {
        $db = $this->wikiDatabase();
        $recent = (new \DateTimeImmutable('-2 days', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $this->revisions($db, 'OldPage', ['2020-01-01 10:00:00', '2020-02-01 10:00:00', $recent]);

        $this->purge($db, days: 30, hibernated: false);

        $this->assertSame(2, $this->countRevisions($db));
        $this->assertSame(
            ['2020-02-01 10:00:00', $recent],
            array_column($db->loadAll('SELECT time FROM ' . $db->prefixTable('pages') . ' ORDER BY time'), 'time')
        );
    }

    /** A page whose only old revision is followed by its current version: the one from before the window survives, so nothing goes. */
    public function testASingleRevisionFromBeforeTheWindowIsNotPurged(): void
    {
        $db = $this->wikiDatabase();
        $this->revisions($db, 'OldPage', ['2020-01-01 10:00:00', (new \DateTimeImmutable('-2 days', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')]);

        $this->purge($db, days: 30, hibernated: false);

        $this->assertSame(2, $this->countRevisions($db));
    }

    /** Revisions are compared within one page: another page's newer revision does not condemn this page's only old one. */
    public function testTheRevisionsOfAnotherPageAreNotComparedWithThisOne(): void
    {
        $db = $this->wikiDatabase();
        $recent = (new \DateTimeImmutable('-2 days', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $this->revisions($db, 'LonelyPage', ['2020-01-01 10:00:00', $recent]);
        $this->revisions($db, 'BusyPage', ['2020-02-01 10:00:00', '2020-03-01 10:00:00', '2020-04-01 10:00:00']);

        $this->purge($db, days: 30, hibernated: false);

        $this->assertSame(
            [['LonelyPage', '2020-01-01 10:00:00'], ['BusyPage', '2020-03-01 10:00:00'], ['BusyPage', '2020-04-01 10:00:00'], ['LonelyPage', $recent]],
            array_map(static fn (array $row): array => [$row['tag'], $row['time']], $db->loadAll('SELECT tag, time FROM ' . $db->prefixTable('pages') . ' ORDER BY time')),
            'only the oldest of BusyPage\'s old revisions goes'
        );
    }

    /** SQLite reads `-5 days` negated as no date at all, so the database cannot tell this from a purge that found nothing: the handler must not ask it anything. */
    /** A page in the trash keeps every revision until it is restored or erased (end-users 13). */
    public function testATrashedPageKeepsItsRevisions(): void
    {
        $db = $this->wikiDatabase();
        $this->revisions($db, 'TrashedPage', ['2020-01-01 10:00:00', '2020-02-01 10:00:00', '2020-03-01 10:00:00']);
        $db->query('UPDATE ' . $db->prefixTable('pages') . " SET latest = 'N'");
        $db->query('INSERT INTO ' . $db->prefixTable('triples') . ' (resource, property, value) VALUES (?, ?, ?)', ['TrashedPage', PageManager::TRASH_PROPERTY, '{}']);

        $this->purge($db, days: 30, hibernated: false);

        $this->assertSame(3, $this->countRevisions($db));
    }

    public function testANegativeWindowIsNoWindow(): void
    {
        $db = $this->createMock(DbService::class);
        $db->expects($this->never())->method('loadAll');
        $db->expects($this->never())->method('query');

        $this->purge($db, days: -5, hibernated: false);
    }

    /**
     * The three schedules together, as the queue builds them.
     */
    private function housekeeping(): ProvidesSchedule
    {
        $services = $this->getWiki()->services;
        $schedules = [$services->get(KernelSchedule::class), $services->get(IdentitySchedule::class), $services->get(AdminSchedule::class)];

        return new class($schedules) implements ProvidesSchedule {
            /** @param list<ProvidesSchedule> $schedules */
            public function __construct(private readonly array $schedules)
            {
            }

            public function recurringMessages(): array
            {
                return array_merge(...array_map(static fn (ProvidesSchedule $schedule): array => $schedule->recurringMessages(), $this->schedules));
            }
        };
    }

    /**
     * One tick of the kit's Scheduler over that provider, on that clock: the ids of the housekeeping tasks that come due.
     *
     * @return \Closure(): list<string>
     */
    private function ticker(ProvidesSchedule $provider, MockClock $clock): \Closure
    {
        $kit = $this->kit = new QueueTestKit(clock: $clock, schedule: $provider);

        return static fn (): array => array_values(array_diff($kit->tick(), self::NOT_HOUSEKEEPING));
    }

    /**
     * What a schedule declares, per task id: its message.
     *
     * @return array<string, array{message: ScheduledTask}>
     */
    private function plan(ProvidesSchedule $schedule): array
    {
        $now = new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'));
        $plan = [];
        foreach ($schedule->recurringMessages() as $recurring) {
            $trigger = $recurring->getTrigger();
            foreach ($recurring->getMessages(new MessageContext('test', $recurring->getId(), $trigger, $now)) as $message) {
                $this->assertInstanceOf(ScheduledTask::class, $message);
                if (in_array($message->taskId(), self::NOT_HOUSEKEEPING, true)) {
                    continue;
                }
                $plan[$message->taskId()] = ['message' => $message];
            }
        }

        return $plan;
    }

    /** A throw-away database with the one table the purge reads. */
    private function wikiDatabase(): DbService
    {
        $this->file = sys_get_temp_dir() . '/yw-revisions-' . bin2hex(random_bytes(6)) . '.db';
        $db = new DbService(new ParameterBag([
            'db_driver' => 'sqlite',
            'db_database' => $this->file,
            'table_prefix' => 'ywr_',
            'debug' => false,
        ]));
        $db->query('CREATE TABLE ' . $db->prefixTable('pages') . " (id INTEGER PRIMARY KEY AUTOINCREMENT, tag TEXT NOT NULL, time TEXT NOT NULL, latest TEXT NOT NULL DEFAULT 'N', body TEXT)");
        $db->query('CREATE TABLE ' . $db->prefixTable('triples') . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, resource TEXT NOT NULL, property TEXT NOT NULL, value TEXT NOT NULL)');

        return $db;
    }

    /**
     * Revisions of one page, the newest of them being its current version.
     *
     * @param list<string> $times oldest first
     */
    private function revisions(DbService $db, string $tag, array $times): void
    {
        foreach ($times as $position => $time) {
            $latest = $position === count($times) - 1 ? 'Y' : 'N';
            $db->query('INSERT INTO ' . $db->prefixTable('pages') . ' (tag, time, latest, body) VALUES (?, ?, ?, ?)', [$tag, $time, $latest, 'revision ' . $position]);
        }
    }

    private function countRevisions(DbService $db): int
    {
        return (int)$db->scalar('SELECT COUNT(*) FROM ' . $db->prefixTable('pages'));
    }

    private function purge(DbService $db, int $days, bool $hibernated): void
    {
        $config = new RuntimeConfig();
        $values = ['pages_purge_time' => $days];
        $config->bind($values);
        $hibernation = new class(new ParameterBag(), $hibernated) extends HibernationService {
            public function __construct(ParameterBag $params, private readonly bool $asleep)
            {
                parent::__construct($params);
            }

            public function isWikiHibernated(): bool
            {
                throw new \LogicException('the status the container was built with is not the live one');
            }

            public function isWikiHibernatedNow(): bool
            {
                return $this->asleep;
            }
        };

        (new PurgeRevisionsHandler($config, $db, $hibernation, self::getWiki()->services->get(\YesWiki\Identity\Service\ShareCredits::class)))(new PurgeRevisions());
    }
}
