<?php

use Tamtamchik\SimpleFlash\Flash;
use YesWiki\Bazar\Service\EntryManager;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Bazar\Service\Guard;
use YesWiki\Bazar\Service\ListManager;
use YesWiki\Core\Controller\CsrfTokenController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\LinkTracker;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\YesWikiHandler;

class RevisionsHandler extends YesWikiHandler
{
    public function run()
    {
        $this->denyAccessUnlessGranted('read');

        $pageManager = $this->getService(PageManager::class);
        $aclService = $this->getService(AclService::class);
        $linkTracker = $this->getService(LinkTracker::class);

        $restoreRevisionId = $this->getRequest()->isMethod('POST')
            ? $this->getRequest()->request->get('restoreRevisionId')
            : null;

        if ($restoreRevisionId) {
            if (!$aclService->hasAccess('write')) {
                Flash::error(_t('DENY_WRITE'));
            } else {
                try {
                    $this->getService(CsrfTokenController::class)->checkToken('main', 'POST', 'csrf-token', false);
                    $page = $pageManager->getById($restoreRevisionId);
                    if (empty($page) || $page['tag'] !== $this->wiki->GetPageTag()) {
                        Flash::error(_t('REVISION_NOT_FOUND'));
                    } else {
                        $this->restore($page);
                        $linkTracker->registerLinks($pageManager->getOne($page['tag']));
                        Flash::success(_t('SUCCESS_RESTORE_REVISION'));
                    }
                } catch (Throwable $th) {
                    Flash::error($th->getMessage());
                }
            }

            return $this->wiki->Redirect($this->wiki->Href());
        }
        $revisionsCount = $pageManager->countRevisions($this->wiki->GetPageTag());
        $revisions = $pageManager->getRevisions($this->wiki->GetPageTag(), $this->params->get('revisionscount'));
        $entryManager = $this->getService(EntryManager::class);

        return $this->renderInSquelette('@core/handlers/revisions.twig', [
            'revisions' => $revisions,
            'revisionsCount' => $revisionsCount,
            'isEntry' => $entryManager->isEntry($this->wiki->GetPageTag()),
        ]);
    }

    /** Saves an older revision back, through the service that owns the page when it holds an entry, a form or a list. */
    private function restore(array $page): void
    {
        $tag = $page['tag'];
        $data = json_decode($page['body'], true);
        $entryManager = $this->getService(EntryManager::class);
        if ($entryManager->isEntry($tag)) {
            $entryManager->restoreRevision($tag, is_array($data) ? $data : []);
        } elseif ($this->getService(FormManager::class)->isFormPage($tag)) {
            if (!$this->getService(Guard::class)->isAllowed('saisie_formulaire')) {
                throw new Exception(_t('BAZ_NEED_ADMIN_RIGHTS'));
            }
            $this->getService(PageManager::class)->save($tag, $page['body']);
        } elseif ($this->getService(ListManager::class)->isList($tag)) {
            $this->getService(ListManager::class)->update($tag, $data['title'] ?? '', is_array($data['nodes'] ?? null) ? $data['nodes'] : []);
        } else {
            $this->getService(PageManager::class)->save($tag, $page['body'], empty($page['comment_on']) ? '' : $page['comment_on']);
        }
    }
}
