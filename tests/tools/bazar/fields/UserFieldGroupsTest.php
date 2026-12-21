<?php

namespace YesWiki\Test\Bazar\Field;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Bazar\Service\ListManager;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\GroupManager;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** The account created with an entry only joins the groups its form offers. */
class UserFieldGroupsTest extends YesWikiTestCase
{
    private const OFFERED = 'UserFieldGroupsOffered';
    private const RESTRICTED = 'UserFieldGroupsRestricted';
    private const NEW_GROUP = 'UserFieldGroupsNew';
    private const EMAIL = 'userfieldgroupsvisitor@example.com';

    private $wiki;
    private $listId;
    private $formId;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->wiki->services->get(AuthController::class)->logout();
        $this->deleteVisitor();
        $groups = $this->wiki->services->get(GroupManager::class);
        foreach ([self::OFFERED, self::RESTRICTED] as $group) {
            $groups->delete($group);
            $groups->create($group, ['@admins']);
        }
        $groups->delete(self::NEW_GROUP);
        $this->listId = $this->wiki->services->get(ListManager::class)->create('User field groups test', [
            ['id' => self::OFFERED, 'label' => 'Offered', 'children' => []],
        ]);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['utilisateur_wikini']);
        $this->wiki->services->get(AuthController::class)->logout();
        $entryManager = $this->wiki->services->get(EntryManager::class);
        if ($this->formId) {
            foreach ($entryManager->search(['formsIds' => [$this->formId]]) as $entry) {
                $entryManager->delete($entry['id_fiche'], true);
            }
            $this->wiki->services->get(FormManager::class)->delete($this->formId);
        }
        $this->deleteVisitor();
        $groups = $this->wiki->services->get(GroupManager::class);
        foreach ([self::OFFERED, self::RESTRICTED, self::NEW_GROUP] as $group) {
            $groups->delete($group);
        }
        $this->wiki->services->get(PageManager::class)->deleteOrphaned($this->listId);
    }

    private function deleteVisitor(): void
    {
        $userManager = $this->wiki->services->get(UserManager::class);
        if ($user = $userManager->getOneByEmail(self::EMAIL)) {
            $userManager->delete($user);
        }
    }

    public static function submissions(): array
    {
        $radio = 'radio***%s***Commission*** *** *** ***bf_commission*** ***0***0***';
        $checkbox = 'checkbox***%s***Commission*** *** *** ***bf_commission*** ***0***0***';
        $text = 'texte***bf_commission***Commission***60***255*** *** *** ***0***0***';
        $tags = 'tags***bf_commission***Commission*** *** *** *** *** ***0***0***';

        return [
            'an offered group' => [$radio, 'bf_commission', self::OFFERED, [self::OFFERED]],
            'a group the radio does not offer' => [$radio, 'bf_commission', self::RESTRICTED, []],
            'both in a checkbox' => [$checkbox, 'bf_commission', self::OFFERED . ',' . self::RESTRICTED, [self::OFFERED]],
            'a new group the radio does not offer' => [$radio, '+bf_commission', self::NEW_GROUP, []],
            'a group typed in a text field' => [$text, 'bf_commission', self::RESTRICTED, []],
            'a group typed as a tag' => [$tags, 'bf_commission', self::RESTRICTED, []],
            'a group named by the form' => [$radio, '@' . self::RESTRICTED, '', [self::RESTRICTED]],
        ];
    }

    #[DataProvider('submissions')]
    public function testAVisitorOnlyJoinsTheGroupsTheFormOffers(string $fieldTemplate, string $groups, string $value, array $expected)
    {
        $this->formId = (int)$this->wiki->services->get(FormManager::class)->create([
            'bn_label_nature' => 'User field groups test',
            'bn_template' => "texte***bf_titre***Nom***60***255*** *** *** ***1***0***\n"
                . "champs_mail***bf_mail***Email***60***255*** *** *** ***1***0***\n"
                . sprintf($fieldTemplate, $this->listId) . "\n"
                . "utilisateur_wikini***bf_titre***bf_mail*** *** *** ***{$groups}*** *** *** *** ***\n",
            'bn_condition' => '',
        ]);

        $entry = $this->wiki->services->get(EntryManager::class)->create($this->formId, [
            'antispam' => 1,
            'bf_titre' => 'User Field Groups Visitor',
            'bf_mail' => self::EMAIL,
            'bf_commission' => $value,
            'mot_de_passe_wikini' => 'a-long-enough-password',
            'mot_de_passe_repete_wikini' => 'a-long-enough-password',
        ]);
        $userName = $entry['nomwiki'];

        $groupManager = $this->wiki->services->get(GroupManager::class);
        $joined = array_values(array_filter(
            [self::OFFERED, self::RESTRICTED, self::NEW_GROUP],
            fn ($group) => in_array($userName, $groupManager->getMembers($group), true)
        ));
        $this->assertSame($expected, $joined);
    }
}
