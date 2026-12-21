<?php

namespace YesWiki\Identity\Action;

use YesWiki\Core\YesWikiAction;
use YesWiki\Identity\Service\AclOptions;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Identity\Service\ModuleAclService;
use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Component\Component;
use YesWiki\Kernel\Component\ProvidesComponents;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Service\Journal;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Render\Service\Performer;

/** What `{{editactionsacls}}` and `{{edithandlersacls}}` share: pick an action or a handler, then say who may run it. */
abstract class EditModuleAcls extends YesWikiAction implements RegisteredAction, ProvidesComponents
{
    /** 'action' or 'handler'. */
    abstract protected function kind(): string;

    /** The component's name in the palette. */
    abstract protected function label(): string;

    public function components(): array
    {
        return [
            Component::for(static::performableName())
                ->category(Category::Admin)
                ->label($this->label())
                ->icon('lock')
                ->previewHeight('200px')
                ->adminOnly(),
        ];
    }

    public function run(): string
    {
        if (!$this->getService(AclService::class)->isAdmin()) {
            return $this->alert('danger', _t('BAZ_NEED_ADMIN_RIGHTS'));
        }

        $kind = $this->kind();
        $names = $this->getService(Performer::class)->list($kind);
        sort($names);
        $request = $this->getRequest();
        $posted = $request->request->getString($kind . 'name');
        $asked = $posted ?: $request->query->getString($kind . 'name');
        $chosen = in_array($asked, $names, true) ? $asked : '';

        return $this->render('@core/edit-module-acls.twig', [
            'notice' => $chosen !== '' && $posted !== '' ? $this->save($chosen, $request->request->getString('acl')) : '',
            'kind' => $kind,
            'tag' => $this->getService(PageContext::class)->getTag(),
            'names' => $names,
            'chosen' => $chosen,
            'acl' => $chosen === '' ? '' : $this->getService(ModuleAclService::class)->getModuleAcl($chosen, $kind),
            'options' => $this->getService(AclOptions::class)->for(AclOptions::READ),
        ]);
    }

    private function save(string $name, string $acl): string
    {
        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
        } catch (\Throwable $error) {
            return $this->alert('danger', htmlspecialchars($error->getMessage()));
        }
        $isAction = $this->kind() === 'action';
        if ($this->getService(ModuleAclService::class)->setModuleAcl($name, $this->kind(), $acl)) {
            return $this->alert('danger', _t($isAction ? 'ERROR_WHILE_SAVING_ACL' : 'ERROR_WHILE_SAVING_HANDLER_ACL') . ' ' . $name);
        }
        $this->getService(Journal::class)->audit('acl.change', $name, ['scope' => $this->kind(), 'acl' => $acl]);

        return $this->alert('success', _t($isAction ? 'NEW_ACL_SUCCESSFULLY_SAVED_FOR_ACTION' : 'NEW_ACL_SUCCESSFULLY_SAVED_FOR_HANDLER') . ' ' . $name);
    }

    private function alert(string $type, string $message): string
    {
        return $this->render('@core/alert-message.twig', ['type' => $type, 'message' => $message]);
    }
}
