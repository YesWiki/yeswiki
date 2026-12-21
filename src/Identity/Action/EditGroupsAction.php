<?php

namespace YesWiki\Identity\Action;

use Symfony\Component\HttpFoundation\InputBag;
use YesWiki\Core\YesWikiAction;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AvatarService;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Identity\Service\GroupOperationsService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Component\Component;
use YesWiki\Kernel\Component\ProvidesComponents;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Service\PageContext;

class EditGroupsAction extends YesWikiAction implements RegisteredAction, ProvidesComponents
{
    /** `{{editgroups}}` in page content -- stated, not inferred from the filename. */
    public static function performableName(): string
    {
        return 'editgroups';
    }

    public function components(): array
    {
        return [
            Component::for('editgroups')
                ->category(Category::Admin)
                ->label(_t('AB_management_editgroups_label'))
                ->icon('users')
                ->previewHeight('200px')
                ->adminOnly(),
        ];
    }

    public function run(): string
    {
        if (!$this->getService(AclService::class)->isAdmin()) {
            return $this->render('@core/alert-message.twig', [
                'type' => 'danger',
                'message' => 'EditGroupsAction : ' . _t('BAZ_NEED_ADMIN_RIGHTS'),
            ]);
        }

        $operations = $this->getService(GroupOperationsService::class);
        $post = $this->getRequest()->request;
        $name = $post->getString('groupname') ?: $this->getRequest()->query->getString('group');
        $notice = $this->runPosted($post, $name);

        $groups = [];
        foreach ($operations->getAll() as $group) {
            $groups[$group] = $operations->getMembers($group);
        }
        ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
        $members = $groups[$name] ?? null;
        if ($members !== null && $notice !== null && $notice['type'] === 'danger' && $post->has('action-update')) {
            $members = array_filter($post->all('members'), is_string(...));
        }

        $choices = $members === null ? ['groups' => [], 'accounts' => []] : $this->choices($name, $members, array_keys($groups));

        return $this->render('@core/actions/edit-group-action.twig', [
            'tag' => $this->getService(PageContext::class)->getTag(),
            'notice' => $notice,
            'groups' => $groups,
            'name' => $members === null ? '' : $name,
            'members' => $members ?? [],
            'choices' => $choices,
            'avatars' => array_map($this->getService(AvatarService::class)->forName(...), array_combine($choices['accounts'], $choices['accounts'])),
        ]);
    }

    /**
     * Creates, saves or deletes the group a form named, and says how it went.
     *
     * @param InputBag<bool|float|int|string> $post
     *
     * @return array{type: string, message: string}|null
     */
    private function runPosted(InputBag $post, string $name): ?array
    {
        if ($post->count() === 0) {
            return null;
        }
        if ($name === '') {
            return ['type' => 'danger', 'message' => _t('NO_VAR_GROUP')];
        }
        $operations = $this->getService(GroupOperationsService::class);
        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
            $done = null;
            if ($post->has('action-create')) {
                $operations->create($name, []);
                $done = 'GROUP_CREATED';
            } elseif ($post->has('action-update')) {
                $operations->update($name, array_map('trim', $post->all('members')));
                $done = 'GROUP_SAVED';
            } elseif ($post->has('action-delete')) {
                $operations->delete($name);
                $done = 'GROUP_DELETED';
            }

            return $done === null ? null : ['type' => 'success', 'message' => str_replace('{group}', $name, _t($done))];
        } catch (\Throwable $refused) {
            return ['type' => 'danger', 'message' => _t('ERROR_WHILE_EDITING_GROUP') . '"' . $name . '" : ' . $refused->getMessage()];
        }
    }

    /**
     * Who can belong to the group, its members first: the other groups, then the accounts and whatever else it already holds.
     *
     * @param array<string>    $members
     * @param list<int|string> $groups
     *
     * @return array{groups: list<string>, accounts: list<string>}
     */
    private function choices(string $name, array $members, array $groups): array
    {
        $others = array_map(static fn (int|string $group): string => '@' . $group, array_diff($groups, [$name]));
        $accounts = array_map(static fn ($user): string => $user['name'], $this->getService(UserManager::class)->getAll());
        $membersFirst = static function (array $names) use ($members): array {
            natcasesort($names);

            return array_values([...array_intersect($names, $members), ...array_diff($names, $members)]);
        };

        return [
            'groups' => $membersFirst($others),
            'accounts' => $membersFirst(array_unique([...$accounts, ...array_diff($members, $others)])),
        ];
    }
}
