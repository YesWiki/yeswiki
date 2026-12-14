<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use YesWiki\Content\Field\BazarField;
use YesWiki\Content\Service\FieldFactory;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** An e-mail or date field stores only an e-mail address or a date, never markup. */
class EmailAndDateFieldValuesTest extends YesWikiTestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wiki'] = $this->getWiki();
        $GLOBALS['yeswikiServices'] = $this->getWiki()->services;
    }

    private function field(string $type, string $name): BazarField
    {
        $values = array_fill(0, 16, '');
        $values[0] = $type;
        $values[1] = $name;
        $values[2] = 'Label';
        $field = $this->getWiki()->services->get(FieldFactory::class)->create($values);
        $this->assertInstanceOf(BazarField::class, $field);

        return $field;
    }

    /** @return array<string, array{string, string}> */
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
    public function testAnEmailIsValidatedOnSave(string $value, string $expected): void
    {
        $this->assertSame($expected, $this->field('champs_mail', 'bf_mail')->formatValuesBeforeSave(['bf_mail' => $value])['bf_mail']);
    }

    /** @return array<string, array{string, string}> */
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
    public function testADateIsValidatedOnSave(string $value, string $expected): void
    {
        $this->assertSame($expected, $this->field('jour', 'bf_date_ouverture')->formatValuesBeforeSave(['bf_date_ouverture' => $value])['bf_date_ouverture']);
    }

    /** @return array<string, array{string}> */
    public static function storedInvalidDates(): array
    {
        return [
            'markup' => ['<img src=x onerror=alert(1)>'],
            'words' => ['next tuesday'],
        ];
    }

    #[DataProvider('storedInvalidDates')]
    public function testAStoredInvalidDateRendersAsEmpty(string $stored): void
    {
        $field = $this->field('jour', 'bf_date_ouverture');
        $entry = ['id_fiche' => 'InvalidDateEntry', 'bf_date_ouverture' => $stored];

        $this->assertSame('', $field->renderStaticIfPermitted($entry));
        $this->assertStringNotContainsString('onerror', (string)$field->renderInputIfPermitted($entry));
    }
}
