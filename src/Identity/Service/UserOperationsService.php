<?php

namespace YesWiki\Identity\Service;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Content\Service\PageManager;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Entity\User;
use YesWiki\Identity\Exception\BadFormatPasswordException;
use YesWiki\Identity\Exception\DeleteUserException;
use YesWiki\Identity\Exception\UserEmailAlreadyUsedException;
use YesWiki\Identity\Service\SignIn\ProviderRegistry;
use YesWiki\Kernel\Service\ConfigurationFileProvider;
use YesWiki\Kernel\Service\ConfigurationService;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\EventDispatcher;
use YesWiki\Kernel\Service\HibernationService;

class UserOperationsService extends YesWikiController
{
    use LimitationsTrait;

    public const DEFAULT_NAME_MAX_LENGTH = 80;
    public const DEFAULT_EMAIL_MAX_LENGTH = 254;

    /**
     * Rules for user name : - do not start by "!", "#" and "@" ; - do not contains "<", ">", "\", "/" anywhere ; - strictly more than 2 chars.
     *
     * @var string
     */
    public const PATTERN_USER_NAME = '^[^!#@*+%<>\\\\\/\\s][^<>\\\\\/\\r\\n]{2,}$';

    /** @var array<string, mixed> */
    private array $limitations = [];

    protected AuthenticationService $authenticationService;
    protected DbService $dbService;
    protected GroupOperationsService $groupOperationsService;
    protected PageManager $pageManager;
    protected ParameterBagInterface $params;
    protected HibernationService $hibernationService;
    protected GroupManager $groupManager;
    protected UserManager $userManager;
    protected ProviderRegistry $providerRegistry;

    public function __construct(
        AuthenticationService $authenticationService,
        DbService $dbService,
        GroupOperationsService $groupOperationsService,
        PageManager $pageManager,
        ParameterBagInterface $params,
        HibernationService $hibernationService,
        GroupManager $groupManager,
        UserManager $userManager,
        ProviderRegistry $providerRegistry
    ) {
        $this->authenticationService = $authenticationService;
        $this->dbService = $dbService;
        $this->groupOperationsService = $groupOperationsService;
        $this->pageManager = $pageManager;
        $this->params = $params;
        $this->hibernationService = $hibernationService;
        $this->groupManager = $groupManager;
        $this->userManager = $userManager;
        $this->providerRegistry = $providerRegistry;
        $this->initLimitations();
    }

    /**
     * Initializes object limitation properties using values from the config file.
     *
     * @return void
     */
    private function initLimitations()
    {
        $this->limitations = [];
        $this->initLimitationHelper(
            'user_name_max_length',
            'nameMaxLength',
            self::DEFAULT_NAME_MAX_LENGTH,
            'USER_NAME_MAX_LENGTH_NOT_INT'
        );
        $this->initLimitationHelper(
            'user_email_max_length',
            'emailMaxLength',
            self::DEFAULT_EMAIL_MAX_LENGTH,
            'USER_EMAIL_MAX_LENGTH_NOT_INT'
        );
    }

    /**
     * create a user for e-mail check is existing e-mail.
     *
     * @param array<string, mixed> $newValues (associative array)
     *
     * @return User|null $user
     *
     * @throws \Exception
     */
    public function create(array $newValues): ?User
    {
        $newValues = $this->sanitizeValues($newValues);
        if (!empty($this->userManager->getOneByName($newValues['name']))) {
            throw new \Exception(str_replace('{currentName}', $newValues['name'], _t('USERSETTINGS_NAME_ALREADY_USED')));
        }
        if (!empty($this->userManager->getOneByEmail($newValues['email']))) {
            throw new \Exception(str_replace('{email}', $newValues['email'], _t('USERSETTINGS_EMAIL_ALREADY_USED')));
        }

        $user = $this->userManager->create($newValues);
        if (!empty($user)) {
            return $user;
        }
        throw new \Exception(_t('USER_CREATION_FAILED') . '.');
    }

    /**
     * update user params for e-mail check is existing e-mail.
     *
     * @param array<string, mixed> $newValues (associative array)
     *
     * @throws BadFormatPasswordException
     * @throws \Exception
     * @throws UserEmailAlreadyUsedException
     */
    public function update(User $user, array $newValues): bool
    {
        $newValues = array_diff_key($newValues, array_flip($this->managedKeys($user)));
        $newValues = $this->sanitizeValues($newValues);
        $this->userManager->update($user, $newValues);
        if (isset($newValues['password'])) {
            $updatedUser = $this->userManager->getOneByName($user['name']);
            if ($updatedUser === null) {
                throw new \Exception(_t('USERSTABLE_NOT_EXISTING_USER', ['username' => $user['name']]));
            }
            $this->authenticationService->setPassword($updatedUser, $newValues['password']);
        }

        return true;
    }

    /**
     * The account fields only the provider writes: email, mapped extra fields and the password of a linked account.
     *
     * @return list<string>
     */
    public function managedKeys(User $user): array
    {
        $providerId = $user->provider();
        if ($providerId === null) {
            return [];
        }
        $keys = ['email', 'password'];
        $config = $this->providerRegistry->config($providerId);
        foreach (array_keys($config->extraFields ?? []) as $field) {
            $keys[] = (string)$field;
        }

        return array_values(array_unique($keys));
    }

    /**
     * sanitize values.
     *
     * @param array<string, mixed> $newValues (associative array)
     *
     * @return array<string, mixed> $sanitizedValues
     *
     * @throws \Exception
     */
    private function sanitizeValues(array $newValues): array
    {
        if (isset($newValues['name'])) {
            $newValues['name'] = $this->sanitizeName($newValues['name']);
        }
        if (isset($newValues['email'])) {
            $newValues['email'] = $this->sanitizeEmail($newValues['email']);
        }
        if (isset($newValues['revisioncount'])) {
            $newValues['revisioncount'] = $this->sanitizeCount($newValues['revisioncount'], 'revisioncount');
        }
        if (isset($newValues['changescount'])) {
            $newValues['changescount'] = $this->sanitizeCount($newValues['changescount'], 'changescount');
        }
        if (isset($newValues['show_comments'])) {
            $newValues['show_comments'] = $this->sanitizeBoolean($newValues['show_comments'], 'show_comments');
        }
        if (isset($newValues['doubleclickedit'])) {
            $newValues['doubleclickedit'] = $this->sanitizeBoolean($newValues['doubleclickedit'], 'doubleclickedit');
        }
        if (isset($newValues['motto'])) {
            $newValues['motto'] = $this->sanitizeString($newValues['motto'], 'motto');
        }

        return $newValues;
    }

    /**
     * delete a user but check if possible before.
     *
     * @throws DeleteUserException
     * @throws \Exception
     */
    public function delete(User $user): void
    {
        if ($this->hibernationService->isWikiHibernated()) {
            throw new \Exception(_t('WIKI_IN_HIBERNATION'));
        }
        if (!$this->getService(AclService::class)->isAdmin()) {
            throw new DeleteUserException(_t('USER_MUST_BE_ADMIN_TO_DELETE') . '.');
        }
        if ($this->isRunner($user)) {
            throw new DeleteUserException(_t('USER_CANT_DELETE_ONESELF') . '.');
        }
        $this->purge($user);
    }

    /**
     * Removes the account and every trace of it: the groups it was alone in, its memberships, what it owned. No check on who asks -- the console is an operator by definition; the web goes through delete().
     *
     * @throws DeleteUserException
     * @throws \Exception
     */
    public function purge(User $user): void
    {
        if ($this->hibernationService->isWikiHibernated()) {
            throw new \Exception(_t('WIKI_IN_HIBERNATION'));
        }
        $this->removeFromGroups($user);
        $this->removeFromAcls($user);
        $this->removeOwnership($user);
        $this->userManager->delete($user);
        $this->getService(EventDispatcher::class)->yesWikiDispatch('user.deleted', ['name' => (string)$user['name']]);
    }

    /**
     * get first admin name.
     *
     * @return string $adminName
     *
     * @throws \Exception
     */
    public function getFirstAdmin(): string
    {
        $admins = $this->groupOperationsService->getMembersText(ADMIN_GROUP);
        $admins = str_replace(["\r\n", "\r"], "\n", $admins);
        $admins = explode("\n", $admins);
        foreach ($admins as $line) {
            $line = trim($line);
            if (
                !empty($line)
                && !in_array(substr($line, 0, 1), ['@', '!', '#'])
            ) {
                $adminUser = $this->userManager->getOneByName($line);
                if (!empty($adminUser['name'])) {
                    $admin = $adminUser['name'];
                    break;
                }
            }
        }
        if (empty($admin)) {
            throw new \Exception('No admin found');
        }

        return $admin;
    }

    /** check if current user is the user to delete. */
    private function isRunner(User $user): bool
    {
        $loggedUser = $this->authenticationService->getLoggedUser();

        return !empty($loggedUser) && ($loggedUser['name'] == $user['name']);
    }

    /**
     * Removes the user, and its `!` exclusions, from every group, dropping the groups left empty; refuses before touching anything to empty the admins group.
     *
     * @throws DeleteUserException
     */
    private function removeFromGroups(User $user): void
    {
        $obsolete = [$user['name'], '!' . $user['name']];
        $updates = [];
        foreach ($this->groupManager->getall() as $group) {
            $members = $this->groupManager->getMembers($group);
            $remaining = array_values(array_diff($members, $obsolete));
            if ($remaining === $members) {
                continue;
            }
            if (empty($remaining) && strtolower($group) === ADMIN_GROUP) {
                throw new DeleteUserException(_t('USER_DELETE_LONE_MEMBER_OF_GROUP') . " ($group).");
            }
            $updates[$group] = $remaining;
        }
        foreach ($updates as $group => $remaining) {
            if (empty($remaining)) {
                $this->groupOperationsService->delete($group);
            } else {
                $this->groupManager->updateMembers($group, $remaining);
            }
        }
    }

    /** Removes the user from page ACLs, from action and handler ACLs and from the default ACLs. */
    private function removeFromAcls(User $user): void
    {
        $name = (string)$user['name'];
        $this->getService(AclService::class)->forgetUser($name);

        $moduleAcls = $this->getService(ModuleAclService::class);
        $permissions = $this->params->has('permissions') ? $this->params->get('permissions') : [];
        foreach (is_array($permissions) ? $permissions : [] as $type => $modules) {
            foreach (is_array($modules) ? $modules : [] as $module => $acl) {
                $remaining = AclService::withoutUser((string)$acl, $name);
                if ($remaining !== null) {
                    $moduleAcls->setModuleAcl((string)$module, (string)$type, $remaining);
                }
            }
        }

        $defaults = [];
        foreach (['default_read_acl', 'default_write_acl', 'default_comment_acl', 'default_suggest_acl'] as $key) {
            $current = $this->params->has($key) ? $this->params->get($key) : '';
            $remaining = is_string($current) ? AclService::withoutUser($current, $name) : null;
            if ($remaining !== null) {
                $defaults[$key] = $remaining;
            }
        }
        if ($defaults !== []) {
            $config = $this->getService(ConfigurationService::class)->getConfiguration(ConfigurationFileProvider::getConfigFileFromEnv());
            $config->load();
            foreach ($defaults as $key => $value) {
                $config[$key] = $value;
            }
            $config->write();
        }
    }

    /**
     * Hands every page the user owns over to the first admin.
     *
     * @throws \Exception
     */
    private function removeOwnership(User $user): void
    {
        $pagesWhereOwner = $this->dbService->loadAll("
            SELECT tag FROM {$this->dbService->prefixTable('pages')}
            WHERE owner = ?
            AND latest = 'Y' ;
        ", [$user['name']]);
        $pagesWhereOwner = array_map(function ($page) {
            return $page['tag'];
        }, $pagesWhereOwner);

        $firstAdmin = $this->getFirstAdmin();
        foreach ($pagesWhereOwner as $tag) {
            $this->pageManager->setOwner($tag, $firstAdmin);
        }
    }

    /**
     * check if value is int and return new value.
     *
     * @param mixed $value as it came out of the submitted values
     *
     * @throws \Exception
     */
    private function sanitizeCount($value, string $propertyName): int
    {
        if (!filter_var($value, FILTER_VALIDATE_INT) || $value < 0) {
            throw new \Exception(_t('USER_YOU_MUST_SPECIFY_A_POSITIVE_INTEGER_FOR', ['name' => $propertyName]));
        }

        return intval($value);
    }

    /**
     * check if value is Y or N and return new value.
     *
     * @param mixed $value as it came out of the submitted values
     *
     * @throws \Exception
     */
    private function sanitizeBoolean($value, string $propertyName): string
    {
        $value = strtolower($value);
        if (!in_array($value, ['o', 'oui', 'y', 'yes', 'n', 'non', 'no', '0', '1', 'true', 'false'])) {
            throw new \Exception(_t('USER_YOU_MUST_SPECIFY_YES_OR_NO', ['name' => $propertyName]));
        }

        return in_array($value, ['o', 'oui', 'y', 'yes', '1', 'true']) ? 'Y' : 'N';
    }

    /**
     * check if value is String and return new value.
     *
     * @param mixed $value as it came out of the submitted values
     *
     * @throws \Exception
     */
    private function sanitizeString($value, string $propertyName): string
    {
        if (!is_scalar($value)) {
            throw new \Exception(_t('USER_YOU_MUST_SPECIFY_A_STRING', ['name' => $propertyName]));
        }

        return strval($value);
    }

    /**
     * check if value is a nameand return new value.
     *
     * @param mixed $value as it came out of the submitted values
     *
     * @throws \Exception
     */
    private function sanitizeName($value): string
    {
        if (!is_scalar($value)) {
            throw new \Exception(_t('USER_YOU_MUST_SPECIFY_A_STRING', ['name' => 'name']));
        }
        $value = trim(strval($value));
        if (empty($value)) {
            throw new \Exception(_t('USER_YOU_MUST_SPECIFY_A_NAME') . '.');
        }
        if (strlen($value) > $this->limitations['nameMaxLength']) {
            throw new \Exception(_t('USER_NAME_S_MAXIMUM_LENGTH_IS') . " {$this->limitations['nameMaxLength']}.");
        }
        if (!preg_match('/' . self::PATTERN_USER_NAME . '/', $value)) {
            throw new \Exception(_t('USER_THIS_IS_NOT_A_VALID_NAME') . '.');
        }

        return $value;
    }

    /**
     * check if value is an email and return new value.
     *
     * @param mixed $value as it came out of the submitted values
     *
     * @throws \Exception
     */
    private function sanitizeEmail($value): string
    {
        if (empty($value)) {
            throw new \Exception(_t('USER_YOU_MUST_SPECIFY_AN_EMAIL') . '.');
        }

        if (!is_scalar($value)) {
            throw new \Exception(_t('USER_YOU_MUST_SPECIFY_A_STRING', ['name' => 'email']));
        }
        $value = strval($value);
        if (strlen($value) > $this->limitations['emailMaxLength']) {
            throw new \Exception(_t('USER_EMAIL_S_MAXIMUM_LENGTH_IS') . " {$this->limitations['emailMaxLength']}.");
        } elseif (!filter_var($value, FILTER_VALIDATE_EMAIL) || preg_match('/["<>\\\\\s]/', $value)) {
            throw new \Exception(_t('USER_THIS_IS_NOT_A_VALID_EMAIL') . '.');
        }

        return $value;
    }
}
