<?php

namespace YesWiki\Identity\Service;

/** The choices an ACL picker offers: who, then, under "only some", which owner, groups and names. */
class AclOptions
{
    public const READ = 'read';
    public const WRITE = 'write';
    public const COMMENT = 'comment';
    public const SUGGEST = 'suggest';

    /** Adding an entry to a form: a list on the form, not on a Content. */
    public const CREATE = 'create';

    /** Sending an entry somebody else decides to add. */
    public const PROPOSE = 'propose';

    /** The list that lets nobody suggest, whatever the wiki's default says. */
    public const SUGGESTIONS_CLOSED = 'suggestions-closed';

    public const ALL = [self::READ, self::WRITE, self::COMMENT, self::SUGGEST];

    /** The list that closes comments. */
    public const COMMENTS_CLOSED = 'comments-closed';

    /** The audience value meaning "the members listed below", which is no rule of its own. */
    public const ONLY_SOME = 'only';

    public function __construct(
        protected GroupOperationsService $groups,
    ) {
    }

    /**
     * The same choices for many pages at once, where leaving a list alone comes first.
     *
     * @return array{audience: list<array{value: string, label: string}>, members: list<array{value: string, label: string}>}
     */
    public function forMany(string $privilege): array
    {
        $options = $this->for($privilege);
        array_unshift($options['audience'], ['value' => '', 'label' => _t('ACLS_NO_CHANGE')]);

        return $options;
    }

    /**
     * @param string $privilege one of READ, WRITE, COMMENT, SUGGEST, CREATE, PROPOSE
     * @param bool   $entry     whether the rights are stamped on bazar entries rather than a page
     *
     * @return array{audience: list<array{value: string, label: string}>, members: list<array{value: string, label: string}>}
     */
    public function for(string $privilege, bool $entry = false): array
    {
        $audience = [];
        if ($privilege === self::COMMENT) {
            $audience[] = ['value' => self::COMMENTS_CLOSED, 'label' => _t('ACLS_COMMENTS_CLOSED')];
        } elseif ($privilege === self::SUGGEST || $privilege === self::PROPOSE) {
            $audience[] = ['value' => self::SUGGESTIONS_CLOSED, 'label' => _t($privilege === self::PROPOSE ? 'ACLS_PROPOSALS_CLOSED' : 'ACLS_SUGGESTIONS_CLOSED')];
        } else {
            $audience[] = ['value' => '*', 'label' => _t('ACLS_EVERYBODY')];
        }
        $audience[] = ['value' => '+', 'label' => _t('ACLS_AUTHENTIFICATED_USERS')];
        $audience[] = ['value' => self::ONLY_SOME, 'label' => _t('ACL_PICKER_ONLY')];

        $members = [];
        if (!in_array($privilege, [self::SUGGEST, self::CREATE, self::PROPOSE], true)) {
            $members[] = ['value' => '%', 'label' => _t($entry ? 'BAZ_FORM_EDIT_OWNER_AND_ADMINS' : 'ACLS_OWNER')];
        }
        if ($entry && !in_array($privilege, [self::COMMENT, self::SUGGEST, self::CREATE, self::PROPOSE], true)) {
            $members[] = ['value' => 'user', 'label' => _t('BAZ_FORM_EDIT_USER')];
        }
        $members[] = ['value' => '@admins', 'label' => _t('ACLS_ADMIN_GROUP')];
        foreach ($this->groups->getAll() as $group) {
            if ($group === 'admins') {
                continue;
            }
            $members[] = ['value' => '@' . $group, 'label' => _t('ACL_PICKER_GROUP', ['name' => $group])];
        }

        return ['audience' => $audience, 'members' => $members];
    }
}
