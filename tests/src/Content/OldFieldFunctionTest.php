<?php

namespace YesWiki\Test\Content;

use YesWiki\Content\Field\OldField;
use YesWiki\Content\Service\FormManager;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A field type may name a function written for the wiki, never one of PHP's own. */
class OldFieldFunctionTest extends YesWikiTestCase
{
    /** @param array<int|string, string> $extra */
    private function field(string $type, array $extra = []): ?OldField
    {
        $prepared = $this->getWiki()->services->get(FormManager::class)->prepareData([
            'template' => [$extra + [0 => $type, 1 => 'bf_old'] + array_fill(0, 16, '')],
        ]);
        $field = $prepared[0] ?? null;

        return $field instanceof OldField ? $field : null;
    }

    public function testAFunctionOfPhpIsNotAFieldType(): void
    {
        $this->assertNull($this->field('phpversion'));
        $this->assertFalse(OldField::canDelegateTo('phpversion'));
        $named = $this->field('old', ['functionName' => 'phpversion']);
        $this->assertNotNull($named);
        $this->assertStringContainsString('yw-alert--danger', (string)$named->renderStaticIfPermitted([]));
    }

    public function testAFunctionOfTheWikiStillIs(): void
    {
        if (!function_exists('yw_test_legacy_field')) {
            eval('function yw_test_legacy_field($form, $template, $mode, $entry) { return "legacy " . $mode; }');
        }

        $this->assertSame('legacy html', $this->field('yw_test_legacy_field')?->renderStaticIfPermitted([]));
    }
}
