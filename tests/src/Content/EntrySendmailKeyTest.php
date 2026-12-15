<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** Only the e-mail fields of a form choose who is notified of an entry. */
class EntrySendmailKeyTest extends YesWikiTestCase
{
    private const FORM_ID = '999963';

    protected function tearDown(): void
    {
        $this->getWiki()->services->get(FormManager::class)->delete(self::FORM_ID);
        parent::tearDown();
    }

    /** @return array<string, array{string, ?string}> */
    public static function forms(): array
    {
        return [
            'no copy to the address' => ['0', null],
            'a copy to the address' => ['1', 'bf_mail'],
        ];
    }

    #[DataProvider('forms')]
    public function testASubmittedSendmailKeyIsIgnored(string $sendMail, ?string $expected): void
    {
        $services = $this->getWiki()->services;
        $services->get(FormManager::class)->create([
            'id' => self::FORM_ID,
            'label' => 'Sendmail key test',
            'template' => json_encode([
                ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre'],
                ['type' => 'champs_mail', 'name' => 'bf_mail', 'label' => 'Email', 'send_email' => $sendMail],
            ]),
            'condition' => '',
        ]);

        $data = $services->get(EntryManager::class)->formatDataBeforeSave([
            'form_id' => self::FORM_ID,
            'bf_titre' => 'Sendmail key test',
            'bf_mail' => 'author@example.com',
            'sendmail' => 'r1,r2',
            'r1' => 'victim1@example.com',
            'r2' => 'victim2@example.com',
        ]);

        $this->assertSame($expected, $data['sendmail'] ?? null);
    }
}
