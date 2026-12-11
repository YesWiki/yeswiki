<?php

namespace YesWiki\Test\Content;

use YesWiki\Content\Service\EntryExtraFieldsService;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Social\Service\ReactionManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * The extra fields of an entry tell a reader nothing the linked entries, the votes and the triples keep from them.
 */
class EntryExtraFieldsTest extends YesWikiTestCase
{
    private const VOTER = 'EntryExtraFieldsVoter';
    private const FAVORITE = 'https://yeswiki.net/vocabulary/favorite';

    /** @var list<int> */
    private array $forms = [];
    /** @var list<string> */
    private array $tags = [];
    private string $public;
    private string $secret;
    private string $open;

    protected function setUp(): void
    {
        $services = $this->getWiki()->services;
        $services->get(AuthenticationService::class)->logout();
        if (!$services->get(UserManager::class)->getOneByName(self::VOTER)) {
            $services->get(UserManager::class)->create(self::VOTER, 'entryextrafields@example.com', 'Aa1!aaaaExtra');
        }
        $title = ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre'];
        $linked = $this->form([$title]);
        $this->secret = $this->entry($linked, ['bf_titre' => 'Extra fields secret'], '@admins');
        $this->open = $this->entry($linked, ['bf_titre' => 'Extra fields open'], '*');
        $linking = $this->form([
            $title,
            ['type' => 'checkboxfiche', 'linked_object' => (string)$linked, 'name' => 'bf_links', 'label' => 'Links'],
            ['type' => 'reactions', 'name' => 'open_vote', 'label' => 'Open'],
            ['type' => 'reactions', 'name' => 'hidden_vote', 'label' => 'Hidden', 'read_access' => '@admins'],
        ]);
        $this->public = $this->entry($linking, ['bf_titre' => 'Extra fields public', 'bf_links' => "{$this->secret},{$this->open}"], '*');
        foreach ([self::VOTER, 'SomeoneElse'] as $user) {
            foreach (['open_vote', 'hidden_vote'] as $reaction) {
                $this->triple(ReactionManager::TYPE_URI, ['user' => $user, 'idReaction' => $reaction, 'id' => 'j-aime', 'date' => '2026-12-11 10:00:00']);
            }
            $this->triple(self::FAVORITE, ['user' => $user]);
        }
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        $services->get(AuthenticationService::class)->logout();
        foreach ($this->tags as $tag) {
            $services->get(TripleStore::class)->delete($tag, ReactionManager::TYPE_URI, null, '', '');
            $services->get(TripleStore::class)->delete($tag, self::FAVORITE, null, '', '');
            $services->get(EntryManager::class)->delete($tag, true);
            $services->get(AclService::class)->delete($tag);
        }
        foreach ($this->forms as $form) {
            $services->get(FormManager::class)->delete($form);
        }
        if ($user = $services->get(UserManager::class)->getOneByName(self::VOTER)) {
            $services->get(UserManager::class)->delete($user);
        }
    }

    public function testOnlyTheReadableLinkedEntriesAreServed(): void
    {
        $linked = $this->extra('linked_data');

        $this->assertSame([$this->open], array_keys($linked['bf_links']));
        $this->assertStringNotContainsString('Extra fields secret', (string)json_encode($linked));
    }

    public function testAnAnonymousReaderGetsCountsWithoutTheVoters(): void
    {
        $reactions = $this->extra('reactions');

        $this->assertSame(['open_vote'], array_keys($reactions));
        $this->assertSame(['j-aime' => 2], $reactions['open_vote']['nb_reactions']);
        $this->assertSame([], $reactions['open_vote']['reactions']);
        $this->assertSame(['open_vote'], array_keys($this->extra('reactions_count')));
        $this->assertSame([], $this->extra('triples'));
    }

    public function testAMemberGetsTheirOwnVotesAndTriplesOnly(): void
    {
        $services = $this->getWiki()->services;
        $voter = $services->get(UserManager::class)->getOneByName(self::VOTER);
        $this->assertNotNull($voter);
        $services->get(AuthenticationService::class)->login($voter);

        $this->assertSame([self::VOTER], array_column($this->extra('reactions')['open_vote']['reactions'], 'user'));
        $this->assertStringNotContainsString('SomeoneElse', (string)json_encode($this->extra('triples')));
        $this->assertCount(3, $this->extra('triples'));
    }

    public function testAnUnreadableEntryHasNoExtraFields(): void
    {
        $this->assertNull($this->extra('linked_data', $this->secret));
        $this->assertNull($this->extra('comments_count', $this->secret));
    }

    private function extra(string $name, ?string $tag = null): mixed
    {
        $service = $this->getWiki()->services->get(EntryExtraFieldsService::class);
        $service->setEntryId($tag ?? $this->public);

        return $service->get($name);
    }

    /** @param list<array<string, string>> $template */
    private function form(array $template): int
    {
        $forms = $this->getWiki()->services->get(FormManager::class);
        $id = $forms->findNewId();
        $forms->create(['id' => $id, 'label' => 'Entry extra fields', 'template' => json_encode($template), 'condition' => '']);

        return $this->forms[] = $id;
    }

    /** @param array<string, string> $data */
    private function entry(int $formId, array $data, string $readAcl): string
    {
        $services = $this->getWiki()->services;
        $tag = $services->get(EntryManager::class)->create($formId, ['antispam' => 1] + $data)['tag'];
        $services->get(AclService::class)->save($tag, 'read', $readAcl);

        return $this->tags[] = $tag;
    }

    /** @param array<string, string> $value */
    private function triple(string $property, array $value): void
    {
        $this->getWiki()->services->get(TripleStore::class)->create($this->public, $property, (string)json_encode($value), '', '');
    }
}
