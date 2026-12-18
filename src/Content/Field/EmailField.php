<?php

namespace YesWiki\Content\Field;

use Psr\Container\ContainerInterface;
use YesWiki\Content\Attribute\Field;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Service\AssetRegistry;
use YesWiki\Kernel\Service\PageContext;

#[Field(['champs_mail'])]
class EmailField extends BazarField
{
    use ContributesNoSearchableText;

    /** @var string */
    protected $seeEmailAcls;
    /** @var bool */
    protected $sendMail;
    /** @var bool */
    protected $showContactForm;

    protected const FIELD_SHOW_CONTACT_FORM = 6;
    protected const FIELD_SEE_MAIL_ACLS = 4;
    protected const FIELD_SEND_EMAIL = 9;

    /**
     * @param array<int|string, mixed> $values
     */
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
            [$this->propertyName => filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) && !preg_match('/["<>\\\\\s]/', $value) ? $value : ''],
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
            $this->getService(AssetRegistry::class)->addJsFile('javascripts/contact.js');
        }

        return $this->render('@core/fields/email.twig', [
            'value' => $value,

            'pageTag' => (string)($entry['tag'] ?? ''),
        ]);
    }

    /** Shows the contact button on the entry's own page even to readers who may not see the address. */
    public function renderStaticIfPermitted($entry, ?string $userNameForRendering = null): string
    {
        if (!$this->showContactForm
            || $this->canRead($entry, $userNameForRendering)
            || !parent::canRead($entry, $userNameForRendering)
            || !$this->isOnTheEntryPage($entry, ['show', 'html', 'iframe'])
            || !$this->hasStoredAddress((string)($entry['tag'] ?? ''))) {
            return parent::renderStaticIfPermitted($entry, $userNameForRendering);
        }
        $this->getService(AssetRegistry::class)->addJsFile('javascripts/contact.js');

        return $this->render('@core/fields/email.twig', ['value' => '', 'pageTag' => (string)($entry['tag'] ?? '')]);
    }

    public function canRead($entry, ?string $userNameForRendering = null)
    {
        $canBeRead = parent::canRead($entry, $userNameForRendering);
        if (!$canBeRead || !$this->getShowContactForm()) {
            return $canBeRead;
        }
        $aclService = $this->getService(AclService::class);
        if ($this->getService(PageContext::class)->getTag() === 'api') {
            return false;
        }
        if ($aclService->check($this->getSeeEmailAcls(), $userNameForRendering, true)) {
            return true;
        }
        if ($this->isOnTheEntryPage($entry, ['mail'])) {
            return true;
        }

        return $this->isOnTheEntryPage($entry, ['edit', 'editiframe'])
            && $aclService->hasAccess('write', (string)($entry['tag'] ?? ''), $userNameForRendering ?? '');
    }

    /**
     * @param array<string, mixed>|null $entry
     * @param list<string>              $methods
     */
    private function isOnTheEntryPage(?array $entry, array $methods): bool
    {
        $context = $this->getService(PageContext::class);

        return !empty($entry['tag'])
            && $context->getTag() === $entry['tag']
            && in_array($context->getMethod(), $methods, true);
    }

    private function hasStoredAddress(string $tag): bool
    {
        $body = $this->getService(PageManager::class)->getOne($tag, null, true, true)['body'] ?? null;

        return is_array($body) && !empty($body[$this->propertyName]);
    }

    public function getShowContactForm(): bool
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

    public function acceptsSuggestions(): bool
    {
        return true;
    }
}
