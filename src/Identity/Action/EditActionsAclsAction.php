<?php

namespace YesWiki\Identity\Action;

/** `{{editactionsacls}}`: who may run each action. */
class EditActionsAclsAction extends EditModuleAcls
{
    public static function performableName(): string
    {
        return 'editactionsacls';
    }

    protected function kind(): string
    {
        return 'action';
    }

    protected function label(): string
    {
        return _t('AB_management_editactionsacls_label');
    }
}
