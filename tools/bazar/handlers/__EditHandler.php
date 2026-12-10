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
        $editor = $this->isWikiHibernated() ? null : $this->getService(FormController::class)->editor($tag) ?? $this->getService(ListController::class)->editor($tag);
        if ($editor !== null) {
            $this->wiki->exit($this->wiki->Header() . '<div class="page">' . $editor . '</div>' . $this->wiki->Footer());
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
