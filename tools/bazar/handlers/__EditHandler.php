<?php

namespace YesWiki\Bazar;

use YesWiki\Bazar\Controller\EntryController;
use YesWiki\Bazar\Controller\FormController;
use YesWiki\Bazar\Controller\ListController;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Core\YesWikiHandler;

class __EditHandler extends YesWikiHandler
{
    public function run()
    {
        $entryManager = $this->getService(EntryManager::class);
        $entryController = $this->getService(EntryController::class);

        $tag = $this->wiki->GetPageTag();
        if ($this->wiki->HasAccess('write') && ($editorUrl = $this->getService(FormController::class)->editUrl($tag) ?? $this->getService(ListController::class)->editUrl($tag))) {
            $this->wiki->Redirect($editorUrl);
        }
        if ($this->wiki->HasAccess('write') && $entryManager->isEntry($tag)) {
            $this->output = '<div class="page">';
            ob_start();
            $this->output .= $this->isWikiHibernated()
                ? $this->getMessageWhenHibernated()
                : $entryController->update($this->wiki->GetPageTag());
            $this->output .= ob_get_contents();
            ob_end_clean();
            $this->output .= '</div>';

            $this->output = $this->wiki->Header() . $this->output;
            $this->output .= $this->wiki->Footer();

            $this->wiki->exit($this->output);
        }
    }
}
