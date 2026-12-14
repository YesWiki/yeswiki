<?php

use YesWiki\Core\Service\GroupManager;
use YesWiki\Core\Service\UserManager;
use YesWiki\Core\YesWikiMigration;

/** Takes out of every group the accounts whose name starts with an ACL sign, which the group check reads as `*`, `+` or `%`. */
class RemoveSignedUserNamesFromGroups extends YesWikiMigration
{
    public function run()
    {
        $groupManager = $this->wiki->services->get(GroupManager::class);
        $userManager = $this->wiki->services->get(UserManager::class);
        foreach ($groupManager->getall() as $group) {
            $signed = array_values(array_filter(
                $groupManager->getMembers($group),
                fn (string $member): bool => preg_match('/^!?[*+%]/', $member) === 1
                    && !empty($userManager->getOneByName(ltrim($member, '!')))
            ));
            if (!empty($signed)) {
                $groupManager->removeMembers($group, $signed);
            }
        }
    }
}
