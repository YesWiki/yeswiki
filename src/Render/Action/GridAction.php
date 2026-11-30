<?php

namespace YesWiki\Render\Action;

use YesWiki\Core\YesWikiAction;
use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Component\Component;
use YesWiki\Kernel\Component\ProvidesComponents;
use YesWiki\Kernel\Component\Setting;
use YesWiki\Kernel\Performable\RegisteredAction;

class GridAction extends YesWikiAction implements RegisteredAction, ProvidesComponents
{
    /** `{{grid}}` in page content -- stated, not inferred from the filename. */
    public static function performableName(): string
    {
        return 'grid';
    }

    public function components(): array
    {
        return [
            Component::for('grid')
                ->category(Category::Writing)
                ->label(_t('AB_template_action_grid_label'))
                ->icon('columns')
                ->previewHeight('300px')
                ->wraps(_t('AB_template_action_grid_example'))
                ->addOnly()
                ->settings(
                    Setting::choice('layout', [
                        '6-6' => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_6_6'),
                        '4-8' => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_4_8'),
                        '8-4' => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_8_4'),
                        '3-9' => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_3_9'),
                        '9-3' => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_9_3'),
                        '4-4-4' => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_4_4_4'),
                        '3-3-3-3' => _t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_3_3_3_3'),
                    ])
                        ->label(_t('BAZ_FORM_EDIT_COLUMNS_LAYOUT_LABEL'))
                        ->hint(_t('AB_template_action_grid_layout_hint'))
                        ->suggests('6-6')
                        ->notWritten(),
                ),
        ];
    }

    /**
     * @return string opening markup for the grid row, or the unclosed-element error message
     */
    public function run()
    {
        $class = $this->arguments['class'] ?? '';
        $class = 'yw-row' . ((!empty($class)) ? ' ' . $class : '');
        if (!$this->check_end_elem('grid')) {
            return $this->generate_error_msg('grid');
        }

        return '<!-- start of grid -->' . "\n"
            . '<div class="' . htmlspecialchars($class, ENT_QUOTES) . '">';
    }

    public function end(): string
    {
        return "\n</div> <!-- end of grid -->\n";
    }
}
