<?php

namespace YesWiki\Test\Federation;

use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PublicEntries;
use YesWiki\Federation\Service\ActivityPubService;
use YesWiki\Federation\Service\FederatesEntryChanges;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\GroupManager;
use YesWiki\Kernel\Service\EventDispatcher;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The followers of a form get what an anonymous visitor may read of its entries, whoever saves them. */
class FederatedEntryRightsTest extends YesWikiTestCase
{
    private const FORM_ID = '999947';
    private const SECRET = 'for admins';

    private EntryManager $entries;
    private FormManager $forms;
    private FederatesEntryChanges $subscriber;
    private string $formId = '';

    /** @var list<string> */
    private array $tags = [];

    /** @var list<array{string, array<string, mixed>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        $services = $this->getWiki()->services;
        $this->entries = $services->get(EntryManager::class);
        $this->forms = $services->get(FormManager::class);
        $services->get(AuthenticationService::class)->actAs($services->get(GroupManager::class)->getMembers('admins')[0]);

        $activityPub = $this->createStub(ActivityPubService::class);
        $activityPub->method('publishes')->willReturn(true);
        $activityPub->method('notifyFollowers')->willReturnCallback(function (array $form, array $entry, string $verb): void {
            $this->sent[] = [$verb, $entry];
        });
        $this->subscriber = new FederatesEntryChanges($activityPub, $services->get(PublicEntries::class));
        $services->get(EventDispatcher::class)->addSubscriber($this->subscriber);
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        $services->get(EventDispatcher::class)->removeSubscriber($this->subscriber);
        foreach ($this->tags as $tag) {
            $this->entries->delete($tag, true);
        }
        if ($this->formId !== '') {
            $this->forms->delete($this->formId);
        }
        $services->get(AuthenticationService::class)->actAs(null);
    }

    /** @return array<string, mixed> */
    private function formReadableBy(string $readAcl): array
    {
        return [
            'label' => 'Federated entry rights',
            'entry_read_access' => $readAcl,
            'template' => [
                ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Nom'],
                ['type' => 'texte', 'name' => 'bf_secret', 'label' => 'Secret', 'read_access' => '@admins'],
            ],
            'condition' => '',
        ];
    }

    private function createEntry(string $readAcl): string
    {
        if ($this->formId === '') {
            $this->formId = self::FORM_ID;
            $this->forms->create(['id' => $this->formId] + $this->formReadableBy($readAcl));
        } else {
            $this->forms->update(['id' => $this->formId] + $this->formReadableBy($readAcl));
        }
        $entry = $this->entries->create($this->formId, ['bf_titre' => 'Federated ' . uniqid(), 'bf_secret' => self::SECRET, 'antispam' => 1]);

        return $this->tags[] = (string)$entry['tag'];
    }

    private function edit(string $tag): void
    {
        $this->entries->update($tag, ['bf_titre' => 'Edited', 'antispam' => 1]);
    }

    private function deleteLast(): void
    {
        $this->entries->delete((string)array_pop($this->tags), true);
    }

    private function setReadAcl(string $tag, string $acl): void
    {
        $this->getWiki()->services->get(AclService::class)->save($tag, 'read', $acl);
    }

    /** @return list<string> */
    private function verbs(): array
    {
        return array_column($this->sent, 0);
    }

    public function testAPublicEntryIsSentWithoutItsRestrictedFields(): void
    {
        $this->edit($this->createEntry('*'));

        $this->assertSame(['Create', 'Update'], $this->verbs());
        foreach ($this->sent as [, $entry]) {
            $this->assertStringNotContainsString(self::SECRET, (string)json_encode($entry));
        }
        $this->assertSame('Edited', $this->sent[1][1]['bf_titre']);
    }

    public function testSavingKeepsTheRestrictedFieldsForThoseWhoMayReadThem(): void
    {
        $tag = $this->createEntry('*');
        $this->edit($tag);

        $this->assertSame(self::SECRET, $this->entries->getOne($tag)['bf_secret'] ?? null);
        $this->assertNotSame('', $this->getWiki()->services->get(AuthenticationService::class)->signedInName());
    }

    public function testARestrictedEntryIsNeverSent(): void
    {
        foreach (['@admins', '+', '%'] as $acl) {
            $this->edit($this->createEntry($acl));
            $this->deleteLast();

            $this->assertSame([], $this->verbs(), $acl);
        }
    }

    public function testAnEntryMadePublicIsSentFromItsNextEdit(): void
    {
        $tag = $this->createEntry('@admins');
        $this->setReadAcl($tag, '*');
        $this->edit($tag);

        $this->assertCount(1, $this->sent);
    }

    public function testAnEntryHiddenBeforeAnEditIsNotSentAnyMore(): void
    {
        $tag = $this->createEntry('*');
        $this->setReadAcl($tag, '@admins');
        $this->edit($tag);

        $this->assertSame(['Create'], $this->verbs());
    }

    public function testAnEditThatHidesTheEntryWithdrawsIt(): void
    {
        $tag = $this->createEntry('');
        $this->getWiki()->services->get(AclService::class)->delete($tag, ['read']);
        $this->forms->update(['id' => $this->formId] + $this->formReadableBy('@admins'));
        $this->edit($tag);

        $this->assertSame(['Create', 'Delete'], $this->verbs());
    }

    public function testDeletingAPublicEntryTellsTheFollowers(): void
    {
        $this->createEntry('*');
        $this->deleteLast();

        $this->assertSame(['Create', 'Delete'], $this->verbs());
    }
}
