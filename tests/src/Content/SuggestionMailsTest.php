<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Clock\MockClock;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Message\PurgeClosedSuggestions;
use YesWiki\Content\Message\PurgeSuggestedFiles;
use YesWiki\Content\Message\RemindOwnersOfSuggestions;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\ProposedEntries;
use YesWiki\Content\Service\SuggestionMails;
use YesWiki\Content\Service\SuggestionReminder;
use YesWiki\Content\Service\SuggestionReview;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Identity\Service\OwnerAccounts;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Entity\Event;
use YesWiki\Kernel\Service\DateService;
use YesWiki\Kernel\Service\Lock\Locks;
use YesWiki\Kernel\Service\Mailer;
use YesWiki\Kernel\Service\Queue\QueueScheduleTicker;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;
use YesWiki\Test\Core\SuggestionFixtures;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';
require_once 'tests/SuggestionFixtures.php';

/** The owner hears about what waits, once more after a week, and the author about the decision. */
#[CoversClass(SuggestionMails::class)]
#[CoversClass(SuggestionReminder::class)]
class SuggestionMailsTest extends YesWikiTestCase
{
    use SuggestionFixtures;

    private const PAGE = 'SuggestTestMailsPage';
    private const FORM = '999959';

    /** @var list<array{to: string, subject: string, text: string, html: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::actAs(self::adminName());
        $this->createPeople();
        $this->createPage(self::PAGE, [PageBody::CONTENT => 'depart', 'title' => 'Titre']);
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        parent::tearDown();
    }

    public function testTheOwnerIsToldOfASuggestion(): void
    {
        $id = $this->suggest();
        $this->mails()->tellOwner($this->event(self::PAGE, ['suggestion' => $id, 'by' => self::BOB]));

        $this->assertSame([$this->address(self::ALICE)], array_column($this->sent, 'to'));
        foreach ([self::BOB, self::PAGE . '/suggestions', $id] as $expected) {
            $this->assertStringContainsString($expected, $this->sent[0]['text']);
        }
        $this->assertNoBareKey();
    }

    public function testAPageWhoseOwnerIsGoneMailsTheAdmins(): void
    {
        $alice = self::service(UserManager::class)->getOneByName(self::ALICE);
        $this->assertNotNull($alice);
        self::service(UserManager::class)->delete($alice);

        $this->mails()->tellOwner($this->event(self::PAGE, ['suggestion' => 'x', 'by' => self::BOB]));

        $admins = array_map(static fn ($account): string => (string)$account['email'], self::service(OwnerAccounts::class)->admins());
        $this->assertNotSame([], $admins);
        $this->assertEqualsCanonicalizing(array_values(array_filter($admins, static fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) !== false)), array_column($this->sent, 'to'));
    }

    public function testTheAuthorIsToldWhatWasKept(): void
    {
        $id = $this->suggest();
        self::actAs(self::ALICE);
        self::service(SuggestionReview::class)->decide(self::PAGE, $id, 1, (int)$this->row(self::PAGE)['id'], ['content'], [], 'Merci <b>Bob</b>');

        $this->mails()->tellAuthor($this->event(self::PAGE, ['suggestion' => $id]));

        $this->assertSame([$this->address(self::BOB)], array_column($this->sent, 'to'));
        $this->assertStringContainsString('Merci <b>Bob</b>', $this->sent[0]['text']);
        $this->assertStringNotContainsString('<b>Bob', $this->sent[0]['html']);
        $this->assertStringContainsString(self::ALICE, $this->sent[0]['text']);
        $this->assertNoBareKey();
    }

    public function testTheOwnerThenTheProposerHearAboutAProposedEntry(): void
    {
        $id = $this->propose();
        $tag = $this->formTag();
        $this->mails()->tellOwnerOfProposal($this->event($tag, ['proposal' => $id, 'by' => self::BOB, 'title' => 'Suggest test mail']));
        $this->assertSame([$this->address(self::CAROL)], array_column($this->sent, 'to'));
        $this->assertStringContainsString('dashboard/proposals/' . $id, $this->sent[0]['text']);

        self::actAs(self::adminName());
        self::service(ProposedEntries::class)->refuse($id, 1, 'Une autre fois');
        $this->mails()->tellProposer($this->event($tag, ['proposal' => $id]));

        $this->assertSame($this->address(self::BOB), $this->sent[1]['to']);
        $this->assertStringContainsString('Une autre fois', $this->sent[1]['text']);
        $this->assertStringContainsString('Suggest test mail', $this->sent[1]['text']);
        $this->assertNoBareKey();
    }

    public function testWhatWaitsForAWeekIsRemindedOnce(): void
    {
        self::service(PageManager::class)->setOwner(self::PAGE, self::CAROL);
        $this->suggest();
        $this->propose();

        $this->reminder('+6 days')->send();
        $this->assertSame([], $this->toOurs());
        $this->reminder('+8 days', false)->send();
        $this->assertSame([], $this->toOurs(), 'another replica sends it');

        $this->reminder('+8 days')->send();
        $this->assertCount(1, $this->toOurs(), 'one mail for both');
        $this->assertStringContainsString(self::PAGE, $this->toOurs()[0]['text']);
        $this->assertStringContainsString('Suggest test mail', $this->toOurs()[0]['text']);

        $this->reminder('+9 days')->send();
        $this->assertCount(1, $this->toOurs());
        $this->assertNoBareKey();
    }

    public function testTheTasksAreScheduled(): void
    {
        $tasks = array_column(self::service(QueueScheduleTicker::class)->tasks(), 'taskId');
        foreach ([new RemindOwnersOfSuggestions(), new PurgeClosedSuggestions(), new PurgeSuggestedFiles()] as $task) {
            $this->assertContains($task->taskId(), $tasks);
            $this->assertStringNotContainsString('MAINTENANCE_TASK_', $task->label());
            self::assertHandled($task::class);
        }
    }

    private function suggest(): string
    {
        self::actAs(self::BOB);
        $page = self::service(PageManager::class)->getOne(self::PAGE, null, false, true) ?? [];
        self::service(Suggestions::class)->save(self::PAGE, $page['body'], [PageBody::CONTENT => 'de Bob'] + $page['body'], (int)$page['id']);

        return self::service(Suggestions::class)->of(self::PAGE)[0]['id'];
    }

    private function propose(): string
    {
        self::actAs(self::adminName());
        $form = $this->createForm(self::FORM, [['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre']], ['create_access' => '@admins', 'propose_access' => '+']);
        self::service(PageManager::class)->setOwner((string)$form['tag'], self::CAROL);
        self::actAs(self::BOB);
        self::service(ProposedEntries::class)->save($form, ['bf_titre' => 'Suggest test mail']);

        return self::service(ProposedEntries::class)->mine()[0]['id'];
    }

    private function formTag(): string
    {
        return (string)(self::service(\YesWiki\Content\Service\FormManager::class)->getOne(self::FORM)['tag'] ?? '');
    }

    /** @param array<string, string> $data */
    private function event(string $tag, array $data): Event
    {
        return new Event(['id' => $tag, 'data' => ['tag' => $tag] + $data]);
    }

    private function address(string $name): string
    {
        return (string)(self::service(UserManager::class)->getOneByName($name)['email'] ?? '');
    }

    /** @return list<array{to: string, subject: string, text: string, html: string}> */
    private function toOurs(): array
    {
        return array_values(array_filter($this->sent, fn (array $mail): bool => $mail['to'] === $this->address(self::CAROL)));
    }

    private function assertNoBareKey(): void
    {
        $this->assertDoesNotMatchRegularExpression('/\b(SUGGESTION|PROPOSAL)_[A-Z_]+/', implode(array_merge(...array_map(array_values(...), $this->sent))));
    }

    private function mailer(): Mailer
    {
        $mailer = $this->createStub(Mailer::class);
        $mailer->method('queueEmailFromAdmin')->willReturnCallback(function (string $to, string $subject, string $text, string $html = ''): void {
            $this->sent[] = ['to' => $to, 'subject' => $subject, 'text' => $text, 'html' => $html];
        });

        return $mailer;
    }

    private function mails(): SuggestionMails
    {
        return new SuggestionMails(
            self::service(Suggestions::class),
            self::service(SuggestionReview::class),
            self::service(ProposedEntries::class),
            self::service(OwnerAccounts::class),
            self::service(UserManager::class),
            $this->mailer(),
            self::service(TemplateEngine::class),
            self::service(UrlFormatter::class),
            self::service(RuntimeConfig::class),
        );
    }

    /** The reminder at another time, over the test's contents only, so that the developer's own suggestions are not marked. */
    private function reminder(string $when, bool $free = true): SuggestionReminder
    {
        $locks = $this->createStub(Locks::class);
        $locks->method('tryAcquire')->willReturn($free);
        $suggestions = $this->createStub(Suggestions::class);
        $suggestions->method('pending')->willReturnCallback(static fn (): array => array_values(array_filter(self::service(Suggestions::class)->pending(), static fn (array $one): bool => $one['tag'] === self::PAGE)));
        $suggestions->method('markReminded')->willReturnCallback(static fn (string $tag, string $id) => self::service(Suggestions::class)->markReminded($tag, $id));
        $proposals = $this->createStub(ProposedEntries::class);
        $proposals->method('pending')->willReturnCallback(static fn (): array => array_values(array_filter(self::service(ProposedEntries::class)->pending(), static fn (array $one): bool => $one['form'] === self::FORM)));
        $proposals->method('markReminded')->willReturnCallback(static fn (string $id) => self::service(ProposedEntries::class)->markReminded($id));

        return new SuggestionReminder(
            $suggestions,
            $proposals,
            self::service(OwnerAccounts::class),
            $this->mailer(),
            self::service(TemplateEngine::class),
            self::service(UrlFormatter::class),
            self::service(RuntimeConfig::class),
            self::service(DateService::class),
            $locks,
            new MockClock($when),
        );
    }
}
