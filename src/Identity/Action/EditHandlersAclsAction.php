<?php

namespace YesWiki\Identity\Action;

/** `{{edithandlersacls}}`: who may run each handler. */
class EditHandlersAclsAction extends EditModuleAcls
{
    public static function performableName(): string
    {
        return 'edithandlersacls';
    }

    protected function kind(): string
    {
        return 'handler';
    }

    protected function label(): string
    {
        return _t('AB_management_edithandlersacls_label');
    }
}
