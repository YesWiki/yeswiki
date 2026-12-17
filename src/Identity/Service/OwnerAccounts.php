<?php

namespace YesWiki\Identity\Service;

use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Entity\User;

/** Who hears about a Content: its owner, or the admins when nobody owns it or its owner can no longer be written to. */
class OwnerAccounts
{
    public function __construct(
        private readonly PageManager $pages,
        private readonly UserManager $users,
        private readonly GroupOperationsService $groups,
    ) {
    }

    /** @return list<User> the accounts to write to about this Content */
    public function of(string $tag): array
    {
        $owner = (string)$this->pages->getOwner($tag);
        $account = $owner === '' ? null : $this->users->getOneByName($owner);

        return $account !== null && filter_var($account['email'], FILTER_VALIDATE_EMAIL) !== false ? [$account] : $this->admins();
    }

    /** @return list<User> the accounts the admins group names one by one */
    public function admins(): array
    {
        $admins = [];
        foreach (explode("\n", $this->groups->getMembersText(ADMIN_GROUP)) as $line) {
            $line = trim($line);
            $account = $line === '' || in_array($line[0], ['#', '@', '!'], true) ? null : $this->users->getOneByName($line);
            if ($account !== null) {
                $admins[] = $account;
            }
        }

        return $admins;
    }
}
