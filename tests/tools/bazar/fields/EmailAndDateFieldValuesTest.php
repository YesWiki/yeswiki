<?php

namespace YesWiki\Test\Bazar\Field;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** An e-mail or date field stores only an e-mail address or a date, never markup. */
class EmailAndDateFieldValuesTest extends YesWikiTestCase
{
    private $wiki;
    private ?string $formId = null;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $GLOBALS['wiki'] = $this->wiki;
    }

    protected function tearDown(): void
    {
        if ($this->formId !== null) {
            $this->wiki->services->get(FormManager::class)->delete($this->formId);
        }
    }

    private function field(string $line)
    {
        $this->formId = $this->wiki->services->get(FormManager::class)->create([
            'bn_label_nature' => 'Email and date values test form',
            'bn_template' => $line,
            'bn_condition' => '',
        ]);

        return $this->wiki->services->get(FormManager::class)->getOne($this->formId)['prepared'][0];
    }

    public static function emails(): array
    {
        return [
            'address' => [' anon@lab.test ', 'anon@lab.test'],
            'address with markup' => ['anon@lab.test<img src=x onerror=alert(1)>', ''],
            'not an address' => ['hello', ''],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('emails')]
    public function testAnEmailIsValidatedOnSave(string $value, string $expected)
    {
        $field = $this->field('champs_mail***bf_mail***Email*** *** *** *** *** ***0*** *** *** * *** * *** *** *** ***');

        $this->assertSame($expected, $field->formatValuesBeforeSave(['bf_mail' => $value])['bf_mail']);
    }

    public static function dates(): array
    {
        return [
            'day' => ['2026-12-24', '2026-12-24'],
            'date and time' => ['2026-12-24T18:30:00+01:00', '2026-12-24T18:30:00+01:00'],
            'markup' => ['<img src=x onerror=alert(1)>', ''],
            'day followed by markup' => ['2026-12-24<img src=x>', ''],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('dates')]
    public function testADateIsValidatedOnSave(string $value, string $expected)
    {
        $field = $this->field('jour***bf_date_ouverture***Ouverture*** *** *** ***allday*** ***0*** *** *** * *** * *** *** *** ***');

        $this->assertSame($expected, $field->formatValuesBeforeSave(['bf_date_ouverture' => $value])['bf_date_ouverture']);
    }

    public static function storedInvalidDates(): array
    {
        return [
            'markup' => ['<img src=x onerror=alert(1)>'],
            'words' => ['next tuesday'],
        ];
    }

    #[DataProvider('storedInvalidDates')]
    public function testAStoredInvalidDateRendersAsEmpty(string $stored)
    {
        $field = $this->field('jour***bf_date_ouverture***Ouverture*** *** *** ***allday*** ***0*** *** *** * *** * *** *** *** ***');
        $entry = ['id_fiche' => 'InvalidDateEntry', 'id_typeannonce' => $this->formId, 'bf_date_ouverture' => $stored];

        $this->assertSame('', $field->renderStaticIfPermitted($entry));
        $this->assertStringNotContainsString('onerror', $field->renderInputIfPermitted($entry));
    }
}
