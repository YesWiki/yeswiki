<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\CoversClass;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Message\TellOwnersOfSharedEdits;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\SharedEditsDigest;
use YesWiki\Identity\Service\OwnerAccounts;
use YesWiki\Identity\Service\ShareCredits;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\Lock\Locks;
use YesWiki\Kernel\Service\Mailer;
use YesWiki\Kernel\Service\Queue\QueueScheduleTicker;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** Owners get one mail about the edits made through their share links, and only once. */
#[CoversClass(SharedEditsDigest::class)]
#[CoversClass(OwnerAccounts::class)]
class SharedEditsDigestTest extends YesWikiTestCase
{
    private const OWNER = 'SharedEditsOwner';
    private const EMAIL = 'sharededitsowner@example.com';
    private const PAGES = ['SharedEditsOne', 'SharedEditsTwo'];
    private const ORPHAN = 'SharedEditsOrphan';

    /** @var list<array{to: string, text: string, html: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $services = self::getWiki()->services;
        if (!$services->get(UserManager::class)->getOneByName(self::OWNER)) {
            $services->get(UserManager::class)->create(self::OWNER, self::EMAIL, 'Un mot de passe 1!');
        }
        foreach ([...self::PAGES, self::ORPHAN] as $tag) {
            $services->get(PageManager::class)->save($tag, [PageBody::CONTENT => 'texte'], '', true);
            $services->get(PageManager::class)->setOwner($tag, $tag === self::ORPHAN ? '' : self::OWNER);
        }
    }

    protected function tearDown(): void
    {
        $services = self::getWiki()->services;
        self::actAs(null);
        foreach ([...self::PAGES, self::ORPHAN] as $tag) {
            $services->get(PageManager::class)->deleteOrphaned($tag);
        }
        $owner = $services->get(UserManager::class)->getOneByName(self::OWNER);
        if ($owner !== null) {
            $services->get(UserManager::class)->delete($owner);
        }
        parent::tearDown();
    }

    public function testFiveEditsOnTwoPagesMakeOneMailSentOnce(): void
    {
        foreach (['Camille', 'Camille', '<b>Sacha</b>'] as $name) {
            $this->edit(self::PAGES[0], $name);
        }
        $this->edit(self::PAGES[1], 'Camille');
        $this->edit(self::PAGES[1], 'Camille', '');

        $this->digest()->send();

        $this->assertSame([self::EMAIL], array_column($this->sent, 'to'));
        $text = $this->sent[0]['text'];
        foreach ([...self::PAGES, 'relecture', 'Camille (non vérifié)', '<b>Sacha</b>', '/revisions', '/acls#share-links'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertSame(1, substr_count($text, '<b>Sacha</b>'));
        $this->assertStringNotContainsString('<b>Sacha', $this->sent[0]['html']);
        $this->assertStringNotContainsString('SHARED_EDITS_', $text);

        $this->digest()->send();
        $this->assertCount(1, $this->sent);

        $this->edit(self::PAGES[0], 'Dominique');
        $this->digest()->send();
        $this->assertCount(2, $this->sent);
        $this->assertStringNotContainsString('Camille', $this->sent[1]['text']);
    }

    public function testADayWithoutSuchEditsSendsNothing(): void
    {
        $this->digest()->send();

        $this->assertSame([], $this->sent);
    }

    public function testTheOwnersOwnEditsAreLeftOut(): void
    {
        self::actAs(self::OWNER);
        $this->edit(self::PAGES[0], '');
        self::actAs(null);

        $this->digest()->send();

        $this->assertSame([], $this->sent);
    }

    public function testAPageWithoutAnOwnerMailsTheAdmins(): void
    {
        $this->edit(self::ORPHAN, 'Camille');
        $admins = array_map(static fn ($account): string => (string)$account['email'], self::getWiki()->services->get(OwnerAccounts::class)->admins());
        $this->assertNotSame([], $admins);

        $this->digest()->send();

        $this->assertEqualsCanonicalizing(array_values(array_unique($admins)), array_column($this->sent, 'to'));
    }

    public function testAnotherReplicaSendingMeansNothingToDoHere(): void
    {
        $this->edit(self::PAGES[0], 'Camille');

        $this->digest(false)->send();
        $this->assertSame([], $this->sent);

        $this->digest()->send();
        $this->assertCount(1, $this->sent);
    }

    public function testTheTaskIsScheduled(): void
    {
        $tasks = array_column(self::getWiki()->services->get(QueueScheduleTicker::class)->tasks(), 'taskId');

        $this->assertContains((new TellOwnersOfSharedEdits())->taskId(), $tasks);
        $this->assertStringNotContainsString('MAINTENANCE_TASK_', (new TellOwnersOfSharedEdits())->label());
    }

    private function edit(string $tag, string $name, string $link = 'relecture'): void
    {
        $services = self::getWiki()->services;
        $pages = $services->get(PageManager::class);
        $pages->save($tag, [PageBody::CONTENT => uniqid('texte ', true)], '', true);
        $services->get(ShareCredits::class)->record($tag, (int)($pages->getOne($tag, null, false, true)['id'] ?? 0), ['name' => $name, 'link' => 'id-' . $link, 'link_name' => $link]);
    }

    /** The digest of the test's pages only, so that the credits of the developer's wiki stay untold. */
    private function digest(bool $free = true): SharedEditsDigest
    {
        $services = self::getWiki()->services;
        $credits = new class($services->get(TripleStore::class), [...self::PAGES, self::ORPHAN]) extends ShareCredits {
            /** @param list<string> $tags */
            public function __construct(TripleStore $triples, private readonly array $tags)
            {
                parent::__construct($triples);
            }

            public function untold(): array
            {
                return array_values(array_filter(parent::untold(), fn (array $credit): bool => in_array($credit['tag'], $this->tags, true)));
            }
        };
        $mailer = $this->createStub(Mailer::class);
        $mailer->method('queueEmailFromAdmin')->willReturnCallback(function (string $to, string $subject, string $text, string $html = ''): void {
            $this->sent[] = ['to' => $to, 'text' => $text, 'html' => $html];
        });
        $locks = $this->createStub(Locks::class);
        $locks->method('tryAcquire')->willReturn($free);

        return new SharedEditsDigest(
            $credits,
            $services->get(OwnerAccounts::class),
            $services->get(PageManager::class),
            $mailer,
            $services->get(TemplateEngine::class),
            $services->get(UrlFormatter::class),
            $services->get(RuntimeConfig::class),
            $locks,
        );
    }
}
