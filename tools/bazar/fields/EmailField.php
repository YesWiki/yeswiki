<?php

namespace YesWiki\Bazar\Field;

use Psr\Container\ContainerInterface;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\PageManager;

/**
 * @Field({"champs_mail"})
 */
class EmailField extends BazarField
{
    protected $seeEmailAcls;
    protected $sendMail;
    protected $showContactForm;

    protected const FIELD_SHOW_CONTACT_FORM = 6;
    protected const FIELD_SEE_MAIL_ACLS = 4;
    protected const FIELD_SEND_EMAIL = 9;

    public function __construct(array $values, ContainerInterface $services)
    {
        parent::__construct($values, $services);

        $this->type = 'email';
        $this->sendMail = $values[self::FIELD_SEND_EMAIL] == 1;
        $this->showContactForm = $values[self::FIELD_SHOW_CONTACT_FORM] === 'form';
        $this->maxChars = $this->maxChars ?? 255;
        $this->seeEmailAcls = (!empty($values[self::FIELD_SEE_MAIL_ACLS]) && is_string($values[self::FIELD_SEE_MAIL_ACLS]) && !empty(trim($values[self::FIELD_SEE_MAIL_ACLS])))
        ? trim($values[self::FIELD_SEE_MAIL_ACLS])
        : '@admins';
        $this->seeEmailAcls = str_replace(',', "\n", $this->seeEmailAcls);
        $this->maxChars = '';
    }

    public function formatValuesBeforeSave($entry)
    {
        if ($this->sendMail) {
            $sendmailList = !empty($entry['sendmail']) ?
                $entry['sendmail'] . ',' . $this->propertyName
                : $this->propertyName;
            $sendmailArray = ['sendmail' => $sendmailList];
        } else {
            $sendmailArray = [];
        }

        $value = trim((string)$this->getValue($entry));

        return array_merge(
            [$this->propertyName => filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) ? $value : ''],
            $sendmailArray
        );
    }

    protected function renderStatic($entry)
    {
        $value = $this->getValue($entry);
        if (!$value) {
            return '';
        }

        if ($this->showContactForm) {
            $GLOBALS['wiki']->addJavascriptFile('tools/contact/libs/contact.js');
        }

        return $this->render('@bazar/fields/email.twig', [
            'value' => $value,
        ]);
    }

    /** Shows the contact button on the entry's own page even to readers who may not see the address. */
    public function renderStaticIfPermitted($entry, ?string $userNameForRendering = null)
    {
        if (!$this->showContactForm
            || $this->canRead($entry, $userNameForRendering)
            || !parent::canRead($entry, $userNameForRendering)
            || !$this->isOnTheEntryPage($entry, ['show', 'html', 'iframe'])
            || !$this->hasStoredAddress($entry['id_fiche'])) {
            return parent::renderStaticIfPermitted($entry, $userNameForRendering);
        }
        $GLOBALS['wiki']->addJavascriptFile('tools/contact/libs/contact.js');

        return $this->render('@bazar/fields/email.twig', ['value' => '']);
    }

    public function canRead($entry, ?string $userNameForRendering = null)
    {
        $canBeRead = parent::canRead($entry, $userNameForRendering);
        if (!$canBeRead || !$this->getShowContactForm()) {
            return $canBeRead;
        }
        $aclService = $this->getService(AclService::class);
        if ($this->getWiki()->GetPageTag() === 'api') {
            return false;
        }
        if ($aclService->check($this->getSeeEmailAcls(), $userNameForRendering, true)) {
            return true;
        }
        if ($this->isOnTheEntryPage($entry, ['mail'])) {
            return true;
        }

        return $this->isOnTheEntryPage($entry, ['edit', 'editiframe'])
            && $aclService->hasAccess('write', $entry['id_fiche'], $userNameForRendering ?? '');
    }

    private function isOnTheEntryPage($entry, array $methods): bool
    {
        $wiki = $this->getWiki();

        return !empty($entry['id_fiche'])
            && $wiki->GetPageTag() === $entry['id_fiche']
            && in_array($wiki->getMethod(), $methods, true);
    }

    private function hasStoredAddress(string $tag): bool
    {
        $page = $this->getService(PageManager::class)->getOne($tag, null, true, true);
        $body = json_decode($page['body'] ?? '', true);

        return is_array($body) && !empty($body[$this->propertyName]);
    }

    public function getShowContactForm()
    {
        return $this->showContactForm;
    }

    public function getSeeEmailAcls(): string
    {
        return $this->seeEmailAcls;
    }

    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        return array_merge(
            parent::jsonSerialize(),
            [
                'sendMail' => $this->sendMail,
                'showContactForm' => $this->getShowContactForm(),
                'seeEmailAcls' => $this->getSeeEmailAcls(),
            ]
        );
    }
}
