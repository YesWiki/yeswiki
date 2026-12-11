<?php

namespace YesWiki\Test\Bazar\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\EntryOptionsService;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Bazar\Service\SearchManager;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\Service\UserManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * A field a reader may not read stays hidden from them in search filters and in the entry's translations.
 */
class HiddenFieldDisclosureTest extends YesWikiTestCase
{
    private const OWNER = 'HiddenFieldDisclosureOwner';
    private const TEMPLATE = "texte***bf_titre***Titre***60***255*** *** ***text***1*** *** *** * *** * *** *** *** ***\n"
        . "texte***bf_secret***Secret***60***255*** *** ***text***0*** *** ***@admins*** * *** *** *** ***\n"
        . "texte***bf_mine***Mine***60***255*** *** ***text***0*** *** ***%*** * *** *** *** ***\n"
        . 'champs_mail***bf_mail***Email*** *** *** ***form*** ***0***0*** *** * *** * *** *** *** ***';

    private static string $formId;
    private static string $anonymousTag;
    private static string $ownedTag;
    private $wiki;
    private array $savedConfig;
    private $savedTag;
    private $savedRequest;

    public static function setUpBeforeClass(): void
    {
        $wiki = self::getWiki();
        $GLOBALS['wiki'] = $wiki;
        $auth = $wiki->services->get(AuthController::class);
        $users = $wiki->services->get(UserManager::class);
        $entries = $wiki->services->get(EntryManager::class);
        $acls = $wiki->services->get(AclService::class);
        $auth->logout();
        if (!$users->getOneByName(self::OWNER)) {
            $users->create(['name' => self::OWNER, 'email' => 'hiddenfielddisclosure@example.com', 'password' => 'a-long-enough-password']);
        }
        self::$formId = $wiki->services->get(FormManager::class)->create(['bn_label_nature' => 'Hidden field disclosure', 'bn_template' => self::TEMPLATE, 'bn_condition' => '', 'bn_description' => '']);
        self::$anonymousTag = $entries->create(self::$formId, ['antispam' => 1, 'bf_titre' => 'Public title', 'bf_secret' => 'topsecret', 'bf_mine' => 'mymine', 'bf_mail' => 'hidden@example.org'])['id_fiche'];
        $auth->login($users->getOneByName(self::OWNER));
        self::$ownedTag = $entries->create(self::$formId, ['antispam' => 1, 'bf_titre' => 'Owned title', 'bf_secret' => 'ownersecret', 'bf_mine' => 'ownermine', 'bf_mail' => 'owner@example.org'])['id_fiche'];
        $auth->logout();
        foreach ([self::$anonymousTag, self::$ownedTag] as $tag) {
            $acls->save($tag, 'read', '*');
        }
        $pages = $wiki->services->get(PageManager::class);
        $page = $pages->getOne(self::$anonymousTag, null, false, true);
        $body = json_decode($page['body'], true);
        $body['__translation'] = ['en' => ['bf_titre' => 'Translated title', 'bf_secret' => 'translated secret', 'bf_mine' => 'translated mine', 'bf_mail' => 'translated@example.org']];
        $pages->save(self::$anonymousTag, json_encode($body), '', true);
    }

    public static function tearDownAfterClass(): void
    {
        $wiki = self::getWiki();
        $wiki->services->get(AuthController::class)->logout();
        foreach ([self::$anonymousTag, self::$ownedTag] as $tag) {
            $wiki->services->get(EntryManager::class)->delete($tag, true);
            $wiki->services->get(AclService::class)->delete($tag);
        }
        $wiki->services->get(FormManager::class)->delete(self::$formId);
        $users = $wiki->services->get(UserManager::class);
        if ($user = $users->getOneByName(self::OWNER)) {
            $users->delete($user);
        }
    }

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
        $this->savedTag = $this->wiki->tag;
        $this->savedRequest = $this->wiki->request ?? null;
        $this->savedConfig = array_intersect_key($this->wiki->config, array_flip(['other_languages', 'supported_langs', 'default_language']));
        unset($this->wiki->config['supported_langs']);
        $this->wiki->config['default_language'] = 'fr';
        $this->wiki->config['other_languages'] = ['en'];
        $this->wiki->services->get(AuthController::class)->logout();
    }

    protected function tearDown(): void
    {
        foreach (['other_languages', 'supported_langs', 'default_language'] as $key) {
            unset($this->wiki->config[$key]);
        }
        $this->wiki->config = array_merge($this->wiki->config, $this->savedConfig);
        $this->wiki->lang = 'fr';
        $this->wiki->tag = $this->savedTag;
        $this->wiki->request = $this->savedRequest;
        $this->wiki->services->get(AuthController::class)->logout();
    }

    /** @return list<string> the tags a guarded search returns */
    private function found(array $params): array
    {
        $tags = array_keys($this->wiki->services->get(SearchManager::class)->search($params + ['formsIds' => [self::$formId]], true, true));
        sort($tags);

        return $tags;
    }

    private function loginAsOwner(): void
    {
        $users = $this->wiki->services->get(UserManager::class);
        $this->wiki->services->get(AuthController::class)->login($users->getOneByName(self::OWNER));
    }

    public static function hiddenValueProbes(): array
    {
        return [
            'equality on a group-restricted field' => [['queries' => 'bf_secret=topsecret']],
            'regex on a group-restricted field' => [['queries' => 'bf_secret=/^top/']],
            'comparison on a group-restricted field' => [['queries' => 'bf_secret>=t']],
            'keyword on a group-restricted field' => [['keywords' => 'topsecret', 'searchfields' => 'bf_secret']],
            'equality on an owner-only field' => [['queries' => 'bf_mine=mymine']],
            'equality on a contact-form email' => [['queries' => 'bf_mail=hidden@example.org']],
            'regex on a contact-form email' => [['queries' => 'bf_mail=/^hidden/']],
        ];
    }

    #[DataProvider('hiddenValueProbes')]
    public function testAnAnonymousFilterCannotProbeAHiddenValue(array $params)
    {
        $this->assertNotContains(self::$anonymousTag, $this->found($params));
    }

    #[DataProvider('hiddenValueProbes')]
    public function testAnAnonymousEntryPickerCannotProbeAHiddenValue(array $params)
    {
        $found = $this->wiki->services->get(SearchManager::class)->searchColumns($params + ['formsIds' => [self::$formId]], ['bf_titre']);

        $this->assertArrayNotHasKey(self::$anonymousTag, $found);
    }

    public function testAnEntryPickerNeverShowsATitleItsReaderMayNotRead()
    {
        $forms = $this->wiki->services->get(FormManager::class);
        $entries = $this->wiki->services->get(EntryManager::class);
        $formId = $forms->create(['bn_label_nature' => 'Hidden title disclosure', 'bn_template' => "texte***bf_titre***Titre***60***255*** *** ***text***1*** *** ***@admins*** * *** *** *** ***\n", 'bn_condition' => '', 'bn_description' => '']);
        $tag = $entries->create($formId, ['antispam' => 1, 'bf_titre' => 'Hidden picker title'])['id_fiche'];
        $this->wiki->services->get(AclService::class)->save($tag, 'read', '*');

        try {
            $options = $this->wiki->services->get(EntryOptionsService::class);
            $options->clear();
            $json = $options->json(['queries' => '', 'formsIds' => $formId, 'keywords' => '']);
        } finally {
            $entries->delete($tag, true);
            $this->wiki->services->get(AclService::class)->delete($tag);
            $forms->delete($formId);
        }

        $this->assertStringContainsString($tag, $json);
        $this->assertStringNotContainsString('Hidden picker title', $json);
    }

    public function testAnAnonymousFilterCannotProbeAHiddenTranslation()
    {
        $this->wiki->lang = 'en';

        $this->assertSame([self::$anonymousTag], $this->found(['queries' => 'bf_titre=Translated title']));
        $this->assertSame([], $this->found(['queries' => 'bf_secret=translated secret']));
    }

    public function testAnAnonymousFilterOnAPublicFieldStillWorks()
    {
        $this->assertSame([self::$anonymousTag], $this->found(['queries' => 'bf_titre=Public title']));
    }

    public function testAHiddenFieldFiltersAsTheEmptyValueTheReaderSees()
    {
        $this->assertContains(self::$anonymousTag, $this->found(['queries' => 'bf_secret=']));
    }

    public function testAnOwnerFiltersOnTheirOwnEntry()
    {
        $this->loginAsOwner();

        $this->assertSame([self::$ownedTag], $this->found(['queries' => 'bf_mine=ownermine']));
        $this->assertSame([self::$ownedTag], $this->found(['queries' => 'bf_secret=ownersecret']));
        $this->assertSame([], $this->found(['queries' => 'bf_mine=mymine']));
    }

    public function testTheTranslationOfAnUnreadableFieldIsNotServed()
    {
        $page = $this->wiki->services->get(PageManager::class)->getOne(self::$anonymousTag, null, false);
        $translations = json_decode($page['body'], true)['__translation']['en'] ?? [];

        $this->assertSame('Translated title', $translations['bf_titre'] ?? null);
        $this->assertArrayNotHasKey('bf_secret', $translations);
        $this->assertArrayNotHasKey('bf_mine', $translations);
        $this->assertArrayNotHasKey('bf_mail', $translations);
    }

    #[DataProvider('pageSearches')]
    public function testASiteSearchCannotProbeAHiddenValue(string $action)
    {
        foreach (['topsecret', 'bf_secret___top', 'bf_mail___hidden', 'translated secret', 'mymine'] as $phrase) {
            $this->assertStringNotContainsString(self::$anonymousTag, $this->wiki->Action($action, 1, ['phrase' => $phrase]), $phrase);
        }
        $this->assertStringContainsString(self::$anonymousTag, $this->wiki->Action($action, 1, ['phrase' => 'Public title']));
    }

    #[DataProvider('pageSearches')]
    public function testAnOwnerFindsTheirOwnEntryInASiteSearch(string $action)
    {
        $this->loginAsOwner();

        $this->assertStringContainsString(self::$ownedTag, $this->wiki->Action($action, 1, ['phrase' => 'ownersecret']));
    }

    public static function pageSearches(): array
    {
        return [['newtextsearch'], ['textsearch']];
    }

    public function testATagSpelledInAnotherCaseServesNoHiddenField()
    {
        $page = $this->wiki->services->get(PageManager::class)->getOne(strtolower(self::$anonymousTag), null, false);

        $this->assertSame(self::$anonymousTag, $page['tag']);
        $this->assertStringNotContainsString('topsecret', $page['body']);
        $this->assertStringNotContainsString('hidden@example.org', $page['body']);
    }

    public function testTheApiNeverServesAContactFormEmailWhateverTheQueryStringPretends()
    {
        $this->wiki->tag = 'api';
        $this->wiki->request = Request::create('/?api/entries/html/x&fields=html_output&wiki=api/entries/bazarlist');
        $email = $this->wiki->services->get(FormManager::class)->findFieldFromNameOrPropertyName('bf_mail', self::$formId);

        $this->assertFalse($email->canRead(['id_fiche' => self::$anonymousTag]));
    }

    public function testTheOwnerStillReadsTheirRestrictedFields()
    {
        $this->loginAsOwner();
        $page = $this->wiki->services->get(PageManager::class)->getOne(self::$ownedTag, null, false);

        $this->assertSame('ownersecret', json_decode($page['body'], true)['bf_secret']);
    }
}
