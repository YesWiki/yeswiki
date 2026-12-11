<?php

namespace YesWiki\Test\Bazar\Service;

use YesWiki\Bazar\Service\EntryExtraFieldsService;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\ReactionManager;
use YesWiki\Core\Service\TripleStore;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * The extra fields of an entry tell a reader nothing the linked entries, the votes and the triples keep from them.
 */
class EntryExtraFieldsTest extends YesWikiTestCase
{
    private const VOTER = 'EntryExtraFieldsVoter';
    private const TITLE = "texte***bf_titre***Titre***60***255*** *** ***text***1*** *** *** * *** * *** *** *** ***\n";
    private const FAVORITE = 'https://yeswiki.net/vocabulary/favorite';

    private $wiki;
    private $services;
    private array $forms = [];
    private array $tags = [];
    private string $public;
    private string $secret;
    private string $open;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->services = $this->wiki->services;
        $this->services->get(AuthController::class)->logout();
        $this->services->get(UserManager::class)->create(['name' => self::VOTER, 'email' => 'entryextrafields@example.com', 'password' => 'a-long-enough-password']);

        $linked = $this->form(self::TITLE);
        $this->secret = $this->entry($linked, ['bf_titre' => 'Extra fields secret'], '@admins');
        $this->open = $this->entry($linked, ['bf_titre' => 'Extra fields open'], '*');
        $linking = $this->form(
            self::TITLE
            . "checkboxfiche***{$linked}***Liens*** *** *** ***bf_links*** ***0*** *** *** * *** * *** *** *** ***\n"
            . "reactions***open_vote*** *** *** *** *** *** *** *** *** *** * *** * *** *** *** ***\n"
            . "reactions***hidden_vote*** *** *** *** *** *** *** *** *** *** @admins *** * *** *** *** ***\n"
        );
        $this->public = $this->entry($linking, ['bf_titre' => 'Extra fields public', 'bf_links' => "{$this->secret},{$this->open}"], '*');
        foreach (['open_vote', 'hidden_vote'] as $reaction) {
            foreach ([self::VOTER, 'SomeoneElse'] as $user) {
                $this->triple(ReactionManager::TYPE_URI, ['user' => $user, 'idReaction' => $reaction, 'id' => 'j-aime', 'date' => '2026-12-11 10:00:00']);
            }
        }
        $this->triple(self::FAVORITE, ['user' => self::VOTER]);
        $this->triple(self::FAVORITE, ['user' => 'SomeoneElse']);
    }

    protected function tearDown(): void
    {
        $this->services->get(AuthController::class)->logout();
        foreach ($this->tags as $tag) {
            $this->services->get(TripleStore::class)->delete($tag, ReactionManager::TYPE_URI, null, '', '');
            $this->services->get(TripleStore::class)->delete($tag, self::FAVORITE, null, '', '');
            $this->services->get(EntryManager::class)->delete($tag, true);
            $this->services->get(AclService::class)->delete($tag);
        }
        array_map(fn ($id) => $this->services->get(FormManager::class)->delete($id), $this->forms);
        $users = $this->services->get(UserManager::class);
        $users->delete($users->getOneByName(self::VOTER));
    }

    public function testOnlyTheReadableLinkedEntriesAreServed()
    {
        $linked = $this->extra('linked_data');

        $this->assertSame([$this->open], array_keys(current(array_filter($linked))));
        $this->assertStringNotContainsString('Extra fields secret', json_encode($linked));
    }

    public function testAnAnonymousReaderGetsCountsWithoutTheVoters()
    {
        $reactions = $this->extra('reactions');

        $this->assertSame(['open_vote'], array_keys($reactions));
        $this->assertSame(['j-aime' => 2], $reactions['open_vote']['nb_reactions']);
        $this->assertSame([], $reactions['open_vote']['reactions']);
        $this->assertSame(['open_vote'], array_keys($this->extra('reactions_count')));
    }

    public function testAMemberGetsTheirOwnVotesAndTriplesOnly()
    {
        $this->services->get(AuthController::class)->login($this->services->get(UserManager::class)->getOneByName(self::VOTER));

        $this->assertSame([self::VOTER], array_column($this->extra('reactions')['open_vote']['reactions'], 'user'));
        $this->assertStringNotContainsString('SomeoneElse', json_encode($this->extra('triples')));
        $this->assertCount(3, $this->extra('triples'));
    }

    public function testAnAnonymousReaderGetsNoTriples()
    {
        $this->assertSame([], $this->extra('triples'));
    }

    public function testAnUnreadableEntryHasNoExtraFields()
    {
        $this->assertNull($this->extra('linked_data', $this->secret));
        $this->assertNull($this->extra('comments_count', $this->secret));
    }

    public function testOnlyTheDeclaredExtraFieldsAreServed()
    {
        $this->assertNull($this->extra('Triples'));
    }

    private function extra(string $name, ?string $tag = null)
    {
        $service = $this->services->get(EntryExtraFieldsService::class);
        $service->setEntryId($tag ?? $this->public);

        return $service->get($name);
    }

    private function form(string $template): string
    {
        return $this->forms[] = (string)$this->services->get(FormManager::class)->create(['bn_label_nature' => 'Entry extra fields', 'bn_template' => $template, 'bn_condition' => '', 'bn_description' => '']);
    }

    private function entry(string $formId, array $data, string $readAcl): string
    {
        $tag = $this->services->get(EntryManager::class)->create($formId, ['antispam' => 1] + $data)['id_fiche'];
        $this->services->get(AclService::class)->save($tag, 'read', $readAcl);

        return $this->tags[] = $tag;
    }

    private function triple(string $property, array $value): void
    {
        $this->services->get(TripleStore::class)->create($this->public, $property, json_encode($value), '', '');
    }
}
