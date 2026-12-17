<?php

namespace YesWiki\Content\Service;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use YesWiki\Content\Entity\ContentTypeSchema;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;

/** Who may add an entry to a form: its `create_access` list, everybody when it has none, and who may only propose one. Imports an admin set up do not ask. */
class EntryCreation
{
    public const FORM_PROPERTY = 'create_access';

    public const PROPOSE_PROPERTY = 'propose_access';

    public function __construct(
        private readonly AclService $acls,
        private readonly AuthenticationService $authentication,
        private readonly FormManager $forms,
    ) {
    }

    /** @param array<string, mixed> $form */
    public function isOpenTo(array $form): bool
    {
        $list = self::listOf($form, self::FORM_PROPERTY);

        return $list === '' || $this->acls->check($list, null, true, (string)($form['tag'] ?? ''));
    }

    /**
     * Whether the current person may propose an entry: they have an account, are in the form's `propose_access`, and may not add one themselves.
     *
     * @param array<string, mixed> $form
     */
    public function mayPropose(array $form): bool
    {
        $list = self::listOf($form, self::PROPOSE_PROPERTY);

        return $list !== '' && self::acceptsProposals($form) && !empty($this->authentication->getLoggedUser())
            && !$this->isOpenTo($form) && $this->acls->check($list, null, true, (string)($form['tag'] ?? ''));
    }

    /**
     * Whether entries of this form can wait for a decision: not when it creates accounts, for a password would wait with them.
     *
     * @param array<string, mixed> $form
     */
    public static function acceptsProposals(array $form): bool
    {
        return empty($form['entry_creates_user']) && !ContentTypeSchema::isBuiltIn($form[ContentTypeSchema::CONTENT_TYPE] ?? null);
    }

    /** Stops whoever may not add an entry to this form; a form that does not exist is left to the caller. */
    public function denyUnlessOpen(string $formId): void
    {
        $form = $this->forms->getOne($formId);
        if (!empty($form) && !$this->isOpenTo($form)) {
            throw new AccessDeniedHttpException(_t('ENTRY_CREATION_REFUSED'));
        }
    }

    /**
     * Whether a form that creates accounts asks for one first.
     *
     * @param array<string, mixed> $form
     */
    public function shutsNewcomersOut(array $form): bool
    {
        $list = self::listOf($form, self::FORM_PROPERTY);

        return !empty($form['entry_creates_user']) && $list !== '' && !in_array('*', preg_split('/[\s,]+/', $list) ?: [], true);
    }

    /** @param array<string, mixed> $form */
    private static function listOf(array $form, string $property): string
    {
        $list = $form[$property] ?? '';

        return is_string($list) ? trim($list) : '';
    }
}
