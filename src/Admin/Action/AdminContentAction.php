<?php

namespace YesWiki\Admin\Action;

use YesWiki\Core\YesWikiAction;
use YesWiki\Identity\Service\AclOptions;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\GroupOperationsService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\ThemeManager;

class AdminContentAction extends YesWikiAction implements RegisteredAction
{
    /** `{{admincontent}}` in page content -- stated, not inferred from the filename. */
    public static function performableName(): string
    {
        return 'admincontent';
    }

    /** @return string */
    public function run()
    {
        if (!$this->getService(AclService::class)->isAdmin()) {
            return $this->render('@core/alert-message.twig', [
                'type' => 'danger',
                'message' => _t('ACLS_RESERVED_FOR_ADMINS'),
            ]);
        }

        $dbService = $this->getService(DbService::class);
        $groupOperationsService = $this->getService(GroupOperationsService::class);
        $themeManager = $this->getService(ThemeManager::class);
        $hibernationService = $this->getService(HibernationService::class);

        $forms = [];
        try {
            $forms = $this->getService(\YesWiki\Content\Service\FormManager::class)->getAllLabels();
        } catch (\Throwable $e) {
        }

        $ownersRows = $dbService->loadAll(
            "SELECT DISTINCT owner FROM {$dbService->prefixTable('pages')}"
            . " WHERE latest='Y' AND parent='' AND owner != '' ORDER BY owner ASC"
        );
        $owners = array_column($ownersRows, 'owner');

        $groups = $groupOperationsService->getAll();

        $templates = $themeManager->getTemplates();

        return $this->render('@core/admin-content-action.twig', [
            'owners' => $owners,
            'groups' => $groups,
            'privileges' => AclOptions::ALL,
            'options' => array_combine(AclOptions::ALL, array_map($this->getService(AclOptions::class)->forMany(...), AclOptions::ALL)),
            'users' => array_column($this->getService(UserManager::class)->getAll(['name']), 'name'),
            'forms' => $forms,
            'templates' => $templates,
            'isHibernated' => $hibernationService->isWikiHibernated(),
            'apiUrl' => $this->getService(UrlFormatter::class)->href('', 'api/admin/pages'),
            'bulkApiUrl' => $this->getService(UrlFormatter::class)->href('', 'api/admin/pages/bulk'),
        ]);
    }
}
