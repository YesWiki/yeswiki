<?php

use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\RequestGuard;

$tag = $this->getPageTag();
if ($this->page && !$this->services->get(RequestGuard::class)->linkIsSigned($this->request)) {
    $this->SetMessage(_t('CSRF_TOKEN_FAIL_ERROR'));
} elseif ($this->page) {
    $availableActions = ['opencomments', 'closecomments'];
    if (
        !empty($_GET['action'])
        && in_array($_GET['action'], $availableActions)
        && ($this->UserIsAdmin() || $this->UserIsOwner($tag))
    ) {
        $aclsService = $this->services->get(AclService::class);
        $commentsAcls = $aclsService->load($tag, 'comment');
        $wikiGroups = $this->GetGroupsList();
        switch ($_GET['action']) {
            case 'opencomments':
                if (
                    !empty($_GET['list'])
                    && (in_array($_GET['list'], $wikiGroups, true) || $_GET['list'] == '+')
                ) {
                    $aclsService->save($tag, 'comment', $_GET['list']);
                    $this->SetMessage(_t('YW_COMMENTS_ARE_NOW_OPEN'));
                } else {
                    $this->SetMessage(_t('YW_PROBLEM_WITH_ACLS_LIST'));
                }
                break;
            case 'closecomments':
                if ($commentsAcls != null) {
                    $aclsService->save($tag, 'comment', 'comments-closed');
                    $this->SetMessage(_t('YW_COMMENTS_ARE_NOW_CLOSED'));
                } else {
                    $this->SetMessage(_t('YW_COMMENTS_ALREADY_CLOSED'));
                }
                break;
        }
    }

    if ($this->services->get(AclService::class)->mayClaim($tag)) {
        $this->SetPageOwner($tag, $this->GetUserName());
        $this->SetMessage(_t('YW_YOU_ARE_NOW_OWNER_OF_PAGE'));
    } elseif (!$this->GetPageOwner() && $this->GetUser()) {
        $this->SetMessage(_t('DENY_WRITE'));
    }
}

$this->Redirect($this->href());
