<?php

namespace YesWiki\Import\Action;

use YesWiki\Core\YesWikiAction;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Service\UrlFormatter;

/** `{{adminimporters}}`: what older pages call; the sources have a screen of their own now, and this leads to it. */
class AdminImportersAction extends YesWikiAction implements RegisteredAction
{
    public static function performableName(): string
    {
        return 'adminimporters';
    }

    public function run(): string
    {
        return '<a class="yw-btn" href="' . $this->getService(UrlFormatter::class)->href('', 'dashboard/sources') . '">' . _t('DASHBOARD_SOURCES') . '</a>';
    }
}
