<?php

namespace YesWiki\Identity\Action;

use Symfony\Component\HttpFoundation\InputBag;
use YesWiki\Core\YesWikiAction;
use YesWiki\Identity\Entity\User;
use YesWiki\Identity\Service\AccountActivationService;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\AvatarService;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Identity\Service\SignIn\ProviderRegistry;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Identity\Service\UserOperationsService;
use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Component\Component;
use YesWiki\Kernel\Component\ProvidesComponents;
use YesWiki\Kernel\Component\Setting;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\StringUtilService;

/** `{{userstable}}`: the accounts of the wiki, where an admin creates, edits, deletes and activates them. */
class UsersTableAction extends YesWikiAction implements RegisteredAction, ProvidesComponents
{
    private UserManager $userManager;

    public static function performableName(): string
    {
        return 'userstable';
    }

    public function components(): array
    {
        return [
            Component::for('userstable')
                ->category(Category::Admin)
                ->label(_t('AB_management_userstable_label'))
                ->icon('users')
                ->previewHeight('200px')
                ->adminOnly()
                ->settings(
                    Setting::number('last')
                        ->label(_t('AB_advanced_action_listusers_last_label'))
                        ->hint(_t('AB_advanced_action_listusers_last_hint'))
                        ->default('')
                        ->min(1),
                ),
        ];
    }

    public function formatArguments($arg)
    {
        if (isset($arg['last'])) {
            $last = (int)$arg['last'];
            $last = ($last < 1) ? 12 : $last;
        } else {
            $last = null;
        }

        return [
            'last' => $last,
        ];
    }

    public function run(): string
    {
        $this->userManager = $this->getService(UserManager::class);
        $isAdmin = $this->getService(AclService::class)->isAdmin();
        $notice = $isAdmin ? $this->runPosted($this->getRequest()->request) : '';

        $users = $this->userManager->getAll();
        usort($users, fn ($a, $b) => ($b['signuptime'] ?? '') <=> ($a['signuptime'] ?? ''));
        if (!empty($this->arguments['last'])) {
            $users = array_slice($users, 0, $this->arguments['last']);
        }

        return $this->render('@core/users-table.twig', [
            'connectedUserName' => (string)$this->getService(AuthenticationService::class)->getLoggedUserName(),
            'isAdmin' => $isAdmin,
            'notice' => $notice,
            'tag' => $this->getService(PageContext::class)->getTag(),
            'users' => $this->rows($users),
            'withActivation' => $isAdmin && filter_var($this->params->get('signup_email_activation'), FILTER_VALIDATE_BOOLEAN),
        ]);
    }

    /**
     * @param User[] $users
     *
     * @return list<array<string, mixed>> what a row shows of each account
     */
    private function rows(array $users): array
    {
        $registry = $this->getService(ProviderRegistry::class);
        $avatars = $this->getService(AvatarService::class);
        $activation = $this->getService(AccountActivationService::class);
        $labels = [];

        return array_values(array_map(function (User $user) use ($registry, $avatars, $activation, &$labels) {
            $name = (string)$user['name'];
            $providerId = $user->provider();

            return array_merge($user->getArrayCopy(), [
                'activated' => $activation->isActivated($name),
                'avatar' => $avatars->forName($name),
                'groups' => $this->userManager->groupsWhereIsMember($user),
                'provider' => $providerId === null ? null : ($labels[$providerId] ??= $registry->labelFor($providerId)),
            ]);
        }, $users));
    }

    /**
     * Creates, deletes, activates or blocks the posted account, and answers the message that says how it went.
     *
     * @param InputBag<string> $post
     */
    private function runPosted(InputBag $post): string
    {
        $asked = $post->getString('userstable_action');
        if ($asked === '') {
            return '';
        }
        $name = trim(strip_tags($post->getString('username')));
        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
            $message = match ($asked) {
                'createUser' => $this->createUser($name, $post->getString('email')),
                'deleteUser' => $this->deleteUser($name),
                'activate', 'inactivate' => $this->setActivation($name, $asked === 'activate'),
                default => throw new \InvalidArgumentException(_t('USER_USERSTABLE_MISTAKEN_ARGUMENT')),
            };

            return $this->render('@core/alert-message.twig', ['type' => 'success', 'message' => $message]);
        } catch (\Throwable $error) {
            return $this->render('@core/alert-message.twig', [
                'type' => 'danger',
                'message' => _t('USERSTABLE_FAILED', ['username' => htmlspecialchars($name), 'error' => htmlspecialchars($error->getMessage())]),
            ]);
        }
    }

    private function createUser(string $name, string $email): string
    {
        $user = $this->getService(UserOperationsService::class)->create([
            'name' => $name,
            'email' => $email,
            'password' => StringUtilService::generateRandomString(30),
        ]) ?? throw new \RuntimeException(_t('USER_CREATION_FAILED'));
        $link = htmlspecialchars((string)$this->userManager->sendPasswordRecoveryEmail($user));

        return _t('USERSTABLE_CREATED', ['username' => htmlspecialchars($name)]) . ($link === '' ? '' : "<br><a href=\"$link\">$link</a>");
    }

    private function deleteUser(string $name): string
    {
        $user = $this->userManager->getOneByName($name) ?? throw new \RuntimeException(_t('USERSTABLE_NOT_EXISTING_USER', ['username' => $name]));
        $this->getService(UserOperationsService::class)->delete($user);

        return _t('USERSTABLE_USER_DELETED', ['username' => htmlspecialchars($name)]);
    }

    private function setActivation(string $name, bool $active): string
    {
        $activation = $this->getService(AccountActivationService::class);
        $active ? $activation->activate($name, '', true) : $activation->inactivate($name);

        return _t($active ? 'USERSTABLE_ACTIVATED' : 'USERSTABLE_INACTIVATED', ['username' => htmlspecialchars($name)]);
    }
}
