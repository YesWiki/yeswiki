<?php

namespace YesWiki\Test\Bazar\Service;

use YesWiki\Bazar\Service\ActivityPubService;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\GroupManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The followers of a form get what an anonymous visitor may read of its entries, whoever saves them. */
class EntryFederationAclTest extends YesWikiTestCase
{
    private $wiki;
    private EntryManager $entries;
    private $realService;
    private array $formIds = [];
    private array $tags = [];
    private array $sent = [];

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->entries = $this->wiki->services->get(EntryManager::class);
        $_SESSION['user'] = ['name' => $this->wiki->services->get(GroupManager::class)->getMembers('admins')[0]];

        $service = $this->createStub(ActivityPubService::class);
        $service->method('publishes')->willReturn(true);
        $service->method('notifyFollowers')->willReturnCallback(function ($form, $entry, $type) {
            $this->sent[] = [$type, $entry];
        });
        $property = new \ReflectionProperty(EntryManager::class, 'activityPubService');
        $this->realService = $property->getValue($this->entries);
        $property->setValue($this->entries, $service);
    }

    protected function tearDown(): void
    {
        foreach ($this->tags as $tag) {
            $this->entries->delete($tag, true);
        }
        (new \ReflectionProperty(EntryManager::class, 'activityPubService'))->setValue($this->entries, $this->realService);
        foreach ($this->formIds as $id) {
            $this->wiki->services->get(FormManager::class)->delete($id);
        }
        unset($_SESSION['user']);
    }

    private function createEntry(string $readAcl, string $linkedReadAcl = '', array $values = []): string
    {
        $formId = (int)$this->wiki->services->get(FormManager::class)->create([
            'bn_label_nature' => 'Federation ACL test',
            'bn_template' => "texte***bf_titre***Nom***60***255*** *** *** ***1***0***\n"
                . "texte***bf_secret***Secret***60***255*** *** *** ***0***0*** ***@admins***@admins***\n"
                . "texte***bf_audience***Audience***60***255*** *** *** ***0***0***\n"
                . "acls***{$readAcl}***@admins***comments-closed***" . str_repeat(' ***', 10) . "{$linkedReadAcl}*** ***\n",
            'bn_condition' => '',
        ]);
        $this->formIds[] = $formId;
        $entry = $this->entries->create($formId, $values + ['bf_titre' => 'Federation ACL test ' . uniqid(), 'bf_secret' => 'for admins', 'antispam' => 1]);

        return $this->tags[] = $entry['id_fiche'];
    }

    private function edit(string $tag): void
    {
        $this->entries->update($tag, ['bf_titre' => 'Edited', 'antispam' => 1]);
    }

    private function setReadAcl(string $tag, string $acl): void
    {
        $this->wiki->services->get(AclService::class)->save($tag, 'read', $acl);
    }

    private function sentTypes(): array
    {
        return array_column($this->sent, 0);
    }

    public function testAPublicEntryIsSentWithoutItsRestrictedFields(): void
    {
        $tag = $this->createEntry('*');
        $this->edit($tag);

        $this->assertSame(['Create', 'Update'], $this->sentTypes());
        foreach ($this->sent as [, $entry]) {
            $this->assertStringNotContainsString('for admins', json_encode($entry));
        }
        $this->assertSame('Edited', $this->sent[1][1]['bf_titre']);
    }

    public function testSavingStillKeepsTheRestrictedFieldsForThoseWhoMayReadThem(): void
    {
        $tag = $this->createEntry('*');
        $this->edit($tag);

        $this->assertSame('for admins', $this->entries->getOne($tag)['bf_secret']);
        $this->assertSame('for admins', $this->entries->getOne($tag, false, null, false)['bf_secret']);
        $this->assertNotEmpty($_SESSION['user']['name']);
    }

    public function testARestrictedEntryIsNeverSent(): void
    {
        foreach (['@admins', '+', '%'] as $acl) {
            $tag = $this->createEntry($acl);
            $this->edit($tag);
            $this->entries->delete(array_pop($this->tags), true);
            $this->assertSame([], $this->sentTypes(), $acl);
        }
    }

    public function testAnEntryMadePublicIsSentFromItsNextEdit(): void
    {
        $tag = $this->createEntry('@admins');
        $this->setReadAcl($tag, '*');
        $this->edit($tag);

        $this->assertCount(1, $this->sent);
    }

    public function testARightsFieldWithoutANameStillSetsTheRights(): void
    {
        $tag = $this->createEntry('@admins');

        $this->assertSame('@admins', $this->wiki->services->get(AclService::class)->load($tag, 'read')['list']);
    }

    public function testAnEntryHiddenBeforeAnEditIsNotSentAnyMore(): void
    {
        $tag = $this->createEntry('*');
        $this->setReadAcl($tag, '@admins');
        $this->edit($tag);

        $this->assertSame(['Create'], $this->sentTypes());
    }

    public function testAnEditThatHidesTheEntryWithdrawsIt(): void
    {
        $tag = $this->createEntry('@admins', '{bf_audience}', ['bf_audience' => '*']);
        $this->entries->update($tag, ['bf_titre' => 'Edited', 'bf_audience' => '@admins', 'antispam' => 1]);

        $this->assertSame(['Create', 'Delete'], $this->sentTypes());
    }

    public function testDeletingAPublicEntryTellsTheFollowers(): void
    {
        $this->createEntry('*');
        $this->entries->delete(array_pop($this->tags), true);

        $this->assertSame(['Create', 'Delete'], $this->sentTypes());
    }
}
