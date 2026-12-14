<?php

use YesWiki\Core\YesWikiMigration;
use YesWiki\Identity\Service\GroupManager;
use YesWiki\Identity\Service\UserManager;

/** Takes out of every group the accounts whose name starts with an ACL sign, which the group check reads as `*`, `+` or `%`. */
class SignedUserNamesLeaveTheGroups extends YesWikiMigration
{
    public function run()
    {
        $groups = $this->getService(GroupManager::class);
        $users = $this->getService(UserManager::class);
        foreach ($groups->getall() as $group) {
            $signed = array_values(array_filter(
                $groups->getMembers($group),
                fn (string $member): bool => preg_match('/^!?[*+%]/', $member) === 1
                    && !empty($users->getOneByName(ltrim($member, '!')))
            ));
            if ($signed !== []) {
                $groups->removeMembers($group, $signed);
                $this->say(count($signed) . " account(s) whose name starts with an ACL sign left \"$group\"");
            }
        }
    }
}
