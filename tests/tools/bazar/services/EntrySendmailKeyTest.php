<?php

namespace YesWiki\Test\Bazar\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** Only the e-mail fields of a form choose who is notified of an entry. */
class EntrySendmailKeyTest extends YesWikiTestCase
{
    private $formId;

    protected function tearDown(): void
    {
        if ($this->formId) {
            $this->getWiki()->services->get(FormManager::class)->delete($this->formId);
        }
    }

    public static function forms(): array
    {
        return [
            'no copy to the address' => ['0', null],
            'a copy to the address' => ['1', 'bf_mail'],
        ];
    }

    #[DataProvider('forms')]
    public function testASubmittedSendmailKeyIsIgnored(string $sendMail, ?string $expected)
    {
        $wiki = $this->getWiki();
        $GLOBALS['wiki'] = $wiki;
        $this->formId = (int)$wiki->services->get(FormManager::class)->create([
            'bn_label_nature' => 'Sendmail key test',
            'bn_template' => "texte***bf_titre***Nom***60***255*** *** *** ***1***0***\n"
                . "champs_mail***bf_mail***Email***60***255*** *** *** ***0***{$sendMail}***\n",
            'bn_condition' => '',
        ]);

        $data = $wiki->services->get(EntryManager::class)->formatDataBeforeSave([
            'id_typeannonce' => (string)$this->formId,
            'bf_titre' => 'Sendmail key test',
            'bf_mail' => 'author@example.com',
            'sendmail' => 'r1,r2',
            'r1' => 'victim1@example.com',
            'r2' => 'victim2@example.com',
        ]);

        $this->assertSame($expected, $data['sendmail'] ?? null);
    }
}
