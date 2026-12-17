<?php

namespace YesWiki\Test\Content;

use AltchaOrg\Altcha\Algorithm\Pbkdf2;
use AltchaOrg\Altcha\Altcha;
use AltchaOrg\Altcha\Challenge;
use AltchaOrg\Altcha\Payload;
use AltchaOrg\Altcha\SolveChallengeOptions;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\ProposedEntries;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Identity\Service\InputFilter;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Test\Core\SuggestionFixtures;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';
require_once 'tests/SuggestionFixtures.php';

/** Suggesting, proposing and deciding through the screens, each person with their own account. */
class SuggestionsHttpTest extends YesWikiTestCase
{
    use SuggestionFixtures;

    private const PAGE = 'SuggestTestHttpPage';
    private const PROJECTS = '999948';
    private const ACTIONS = '999949';

    private string $cookieJar = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookieJar = (string)tempnam(sys_get_temp_dir(), 'suggest-cookies');
        if ($this->request('PagePrincipale')['status'] === 0) {
            $this->markTestSkipped('the dev wiki is not being served');
        }
        self::actAs(self::adminName());
        $this->createPeople();
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        @unlink($this->cookieJar);
        parent::tearDown();
    }

    public function testAPageSuggestionFromTheButtonToTheHistory(): void
    {
        $this->createPage(self::PAGE, [PageBody::CONTENT => 'texte-de-depart', 'title' => 'Titre']);
        $this->assertStringNotContainsString(_t('SUGGEST_A_CHANGE'), $this->request(self::PAGE)['body']);

        $this->signIn(self::BOB);
        $this->assertStringContainsString(_t('SUGGEST_A_CHANGE'), $this->request(self::PAGE)['body']);
        $editor = $this->request(self::PAGE . '/edit')['body'];
        $this->assertStringContainsString(_t('SUGGESTION_SEND'), $editor);
        $this->assertStringContainsString('data-yw-suggesting', $editor);
        $this->assertStringNotContainsString('layout_shown', $editor);
        $sent = $this->submit(self::PAGE . '/edit', $editor, '//form[@id="ACEditor"]', ['body' => 'texte-<i>de</i>-bob', 'submit' => InputFilter::EDIT_PAGE_SUBMIT_VALUE]);
        $this->assertSame(302, $sent['status'], $sent['body']);
        $this->assertSame('texte-de-depart', $this->stored(self::PAGE)[PageBody::CONTENT]);
        $this->assertStringContainsString('texte-&lt;i&gt;de&lt;/i&gt;-bob', $this->request(self::PAGE . '/edit')['body']);
        $this->assertStringContainsString(self::PAGE, $this->request('dashboard/suggestions')['body']);
        $this->assertStringContainsString(_t('SUGGESTIONS_NOT_ALLOWED'), $this->request(self::PAGE . '/suggestions')['body']);

        $this->signIn(self::CAROL);
        $this->assertStringNotContainsString('texte-&lt;i&gt;', $this->request(self::PAGE . '/edit')['body']);
        $this->assertStringNotContainsString(self::PAGE, $this->main($this->request('dashboard/suggestions')['body']));

        $this->signIn(self::ALICE);
        $page = $this->request(self::PAGE)['body'];
        $this->assertStringNotContainsString(_t('SUGGEST_A_CHANGE'), $page);
        $this->assertStringContainsString(htmlspecialchars(_t('SUGGESTIONS_WAITING_ONE')), $page);
        $review = $this->request(self::PAGE . '/suggestions')['body'];
        $this->assertStringContainsString('name="review_keep[]"', $review);
        $this->assertStringNotContainsString('texte-<i>', $review);
        $decided = $this->submit(self::PAGE . '/suggestions', $review, '//form[contains(@class, "yw-suggestion")]', ['review_decision' => 'publish', 'review_keep[]' => PageBody::CONTENT, 'review_message' => 'Merci']);
        $this->assertSame(302, $decided['status'], $decided['body']);

        $this->assertSame('texte-<i>de</i>-bob', $this->stored(self::PAGE)[PageBody::CONTENT]);
        $this->assertSame(self::BOB, $this->row(self::PAGE)['user']);
        $this->assertStringContainsString(htmlspecialchars(_t('SUGGESTION_CREDIT', ['name' => self::BOB, 'reviewer' => self::ALICE])), $this->request(self::PAGE . '/revisions')['body']);
        $this->signIn(self::BOB);
        $this->assertStringContainsString('Merci', $this->main($this->request('dashboard/suggestions')['body']));
    }

    public function testASuggestionIsWithdrawnFromTheEditor(): void
    {
        $this->createPage(self::PAGE, [PageBody::CONTENT => 'texte-de-depart']);
        self::actAs(self::BOB);
        $page = self::service(PageManager::class)->getOne(self::PAGE, null, false, true) ?? [];
        self::service(Suggestions::class)->save(self::PAGE, $page['body'], [PageBody::CONTENT => 'x'] + $page['body'], (int)$page['id']);

        $this->signIn(self::BOB);
        $this->submit(self::PAGE . '/edit', $this->request(self::PAGE . '/edit')['body'], '//form[@id="ACEditor"]', ['submit' => 'withdraw']);

        $this->assertSame([], $this->triples(Suggestions::PROPERTY, self::PAGE));
    }

    public function testOneSavePublishesSomeFieldsAndSuggestsOthers(): void
    {
        $this->createForm(self::PROJECTS, [
            ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre'],
            ['type' => 'texte', 'name' => 'bf_tel', 'label' => 'Téléphone'],
            ['type' => 'texte', 'name' => 'bf_statut', 'label' => 'Statut', 'write_access' => '@admins', 'suggest_access' => '+'],
        ]);
        $tag = $this->createEntry(self::PROJECTS, ['bf_titre' => 'Suggest test mixed', 'bf_tel' => '01', 'bf_statut' => 'brouillon'], self::BOB);

        $this->signIn(self::BOB);
        $form = $this->request($tag . '/edit')['body'];
        $saved = $this->submit($tag . '/edit', $form, '//form[@id="bazar-form-' . self::PROJECTS . '"]', ['bf_tel' => '02', 'bf_statut' => 'public', 'valider' => '1']);
        $this->assertSame(302, $saved['status'], $saved['body']);

        $this->assertSame(['02', 'brouillon'], [$this->stored($tag)['bf_tel'], $this->stored($tag)['bf_statut']]);
        $this->assertStringContainsString('"to":"public"', implode($this->triples(Suggestions::PROPERTY, $tag)));
        $after = html_entity_decode($this->request($tag)['body']);
        $this->assertStringContainsString(trim(_t('SUGGESTION_ENTRY_SENT', ['fields' => 'Statut'])), $after);
        $this->assertStringContainsString(_t('SUGGESTION_ENTRY_PUBLISHED', ['fields' => 'Téléphone']), $after);
    }

    public function testAProposedEntryFromTheFormToTheList(): void
    {
        $this->createForm(self::PROJECTS, [['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre']]);
        $project = $this->createEntry(self::PROJECTS, ['bf_titre' => 'Suggest test http project']);
        $form = $this->createForm(self::ACTIONS, [
            ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre', 'required' => '1'],
            ['type' => 'listefiche', 'linked_object' => self::PROJECTS, 'name' => 'bf_projet', 'label' => 'Projet'],
            ['type' => 'fichier', 'name' => 'bf_doc', 'label' => 'Document'],
        ], ['create_access' => '@admins', 'propose_access' => '+']);
        $address = 'BazaR?view=saisir&action=saisir_fiche&id=' . self::ACTIONS;
        $formXpath = '//form[@id="bazar-form-' . self::ACTIONS . '"]';
        $this->assertStringContainsString(htmlspecialchars(_t('ENTRY_CREATION_REFUSED'), ENT_NOQUOTES), $this->request($address)['body']);

        $this->signIn(self::BOB);
        $this->assertStringContainsString(_t('ENTRY_PROPOSE'), $this->request((string)$form['tag'])['body']);
        $this->assertSame(403, $this->request('api/entries/' . self::ACTIONS, ['bf_titre' => 'Suggest test api'])['status']);
        $screen = $this->request($address . '&bf_projet=' . $project)['body'];
        $this->assertStringContainsString('data-yw-suggesting="form:' . self::ACTIONS . '"', $screen);
        $this->assertStringContainsString(_t('PROPOSAL_SEND'), $screen);
        $this->assertMatchesRegularExpression('/<option value="?' . $project . '"?\s+selected/', $screen);
        $refused = $this->submit($address, $screen, $formXpath, ['bf_titre' => '', 'bf_projet' => $project, 'valider' => '1']);
        $this->assertStringContainsString('yw-alert', $refused['body']);
        $this->assertSame([], $this->triples(ProposedEntries::PROPERTY, $project));
        $sent = $this->submit($address, $refused['body'], $formXpath, ['bf_titre' => 'Suggest test http action', 'bf_projet' => $project, 'valider' => '1']);
        $this->assertSame(302, $sent['status'], $sent['body']);
        $this->assertCount(1, $this->triples(ProposedEntries::PROPERTY, $project));
        $id = (string)json_decode($this->triples(ProposedEntries::PROPERTY, $project)[0], true)['id'];
        $this->assertSame(403, $this->request('dashboard/proposals/' . $id)['status']);
        $this->assertStringContainsString('proposal=' . $id, html_entity_decode($this->request('dashboard/suggestions')['body']));

        $again = $this->request($address . '&proposal=' . $id)['body'];
        $this->assertStringContainsString('value="Suggest test http action"', $again);
        $this->submit($address . '&proposal=' . $id, $again, $formXpath, ['bf_titre' => 'Suggest test http changed', 'bf_projet' => $project, 'valider' => '1']);

        $this->signIn(self::ALICE);
        $this->assertStringNotContainsString('Suggest test http changed', $this->request((string)$form['tag'])['body']);
        $this->assertStringContainsString('dashboard/proposals/' . $id, $this->request('dashboard/suggestions')['body']);
        $review = $this->request('dashboard/proposals/' . $id)['body'];
        $this->assertStringContainsString('value="Suggest test http changed"', $review);
        $this->assertStringContainsString('Suggest test http project', $review);
        $decided = $this->submit('dashboard/proposals/' . $id, $review, $formXpath, ['bf_projet' => $project, 'review_decision' => 'publish', 'review_message' => 'Bienvenue']);
        $this->assertSame(302, $decided['status'], $decided['body']);

        $this->assertSame([self::BOB, $project], [$this->row('suggest-test-http-changed')['owner'] ?? null, $this->stored('suggest-test-http-changed')['bf_projet'] ?? null]);
        $this->assertStringContainsString('Suggest test http changed', $this->request((string)$form['tag'])['body']);
        $this->signIn(self::BOB);
        $this->assertStringContainsString('Bienvenue', $this->request('dashboard/suggestions')['body']);
    }

    private function signIn(string $name): void
    {
        file_put_contents($this->cookieJar, '');
        $this->assertSame(200, $this->request('api/login', ['username' => $name, 'password' => self::PASSWORD])['status'], $name);
    }

    /** The dashboard's own part of a screen, without the menus. */
    private function main(string $html): string
    {
        return (string)strstr($html, 'yw-dashboard__canvas');
    }

    /**
     * Posts a form with the values a browser would send, changed by these.
     *
     * @param array<string, string> $values
     *
     * @return array{status: int, body: string}
     */
    private function submit(string $path, string $html, string $xpath, array $values): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $query = new \DOMXPath($document);
        $fields = [];
        $inputs = $query->query($xpath . '//*[self::input or self::textarea or self::select][@name]');
        foreach ($inputs === false ? [] : $inputs as $input) {
            if (!$input instanceof \DOMElement || in_array($input->getAttribute('type'), ['submit', 'checkbox', 'radio', 'file'], true)) {
                continue;
            }
            $selected = $input->tagName === 'select' ? $query->query('.//option[@selected]', $input) : false;
            $fields[$input->getAttribute('name')] = match ($input->tagName) {
                'textarea' => (string)preg_replace('/^\R/', '', $input->textContent),
                'select' => $selected !== false && $selected->item(0) instanceof \DOMElement ? $selected->item(0)->getAttribute('value') : '',
                default => $input->getAttribute('value'),
            };
        }
        $this->assertNotSame([], $fields, 'the form is on the page');
        $widgets = $query->query($xpath . '//altcha-widget');
        foreach ($widgets === false ? [] : $widgets as $widget) {
            if ($widget instanceof \DOMElement) {
                $challenge = Challenge::fromArray(json_decode($widget->getAttribute('challenge'), true));
                $solution = (new Altcha('unused'))->solveChallenge(new SolveChallengeOptions(algorithm: new Pbkdf2(), challenge: $challenge));
                $this->assertNotNull($solution);
                $fields[$widget->getAttribute('name')] = (new Payload($challenge, $solution))->toBase64();
            }
        }
        if (str_contains($html, 'yw-bot-guard-fields')) {
            sleep(4);
        }

        return $this->request($path, $values + $fields);
    }

    /**
     * @param array<string, mixed>|null $post
     *
     * @return array{status: int, body: string}
     */
    private function request(string $path, ?array $post = null): array
    {
        $base = (string)self::service(RuntimeConfig::class)['base_url'];
        if ($base === '' || $this->cookieJar === '') {
            $this->fail('no address or cookie jar');
        }
        $url = $base . (str_ends_with($base, '?') ? preg_replace('/\?/', '&', $path, 1) : $path);
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $this->cookieJar,
            CURLOPT_COOKIEFILE => $this->cookieJar,
            CURLOPT_HTTPHEADER => ['Accept-Language: fr'],
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_NOPROXY => '*',
        ]);
        if ($post !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $post);
        }
        $body = curl_exec($curl);

        return ['status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => (string)$body];
    }
}
