<?php

namespace YesWiki\Bazar\Field;

use Psr\Container\ContainerInterface;
use YesWiki\Bazar\Controller\EntryController;
use YesWiki\Wiki;

/**
 * @Field({"listefiche"})
 */
class SelectEntryField extends EnumField
{
    public $isDistantJson;
    protected $displayMethod;
    protected $baseUrl;

    protected const FIELD_DISPLAY_METHOD = 3;

    public function __construct(array $values, ContainerInterface $services)
    {
        parent::__construct($values, $services);

        $this->displayMethod = $values[self::FIELD_DISPLAY_METHOD];
        $this->isDistantJson = filter_var($this->name, FILTER_VALIDATE_URL);

        if ($this->isDistantJson) {
            $this->prepareJSONEntryField();
        } else {
            $this->options = null;
            $this->baseUrl = null;
        }
    }

    protected function renderInput($entry)
    {
        $url = $this->entryPickerUrl();
        if ($url !== null) {
            $value = (string)$this->getValue($entry);

            return $this->renderEntryPicker($url, $value === '' ? [] : [$value], false);
        }

        return $this->render('@bazar/inputs/select.twig', [
            'value' => $this->getValue($entry),
            'options' => $this->getOptions(),
        ]);
    }

    protected function renderStatic($entry)
    {
        $value = $this->getValue($entry);
        if (!$value) {
            return '';
        }

        if ($this->displayMethod === 'fiche') {
            if ($this->isDistantJson) {
                // TODO display the entry in an iframe ?
                return '';
            }

            // TODO add documentation
            return $this->getService(EntryController::class)->view($value);
        }

        if ($this->isDistantJson) {
            if (!empty($this->optionsUrls[$value])) {
                $entryUrl = $this->optionsUrls[$value];
            } else {
                $entryUrl = $baseUrl . $value;
            }
        } else {
            $entryUrl = $this->services->get(Wiki::class)->Href('', $value);
        }

        $label = $this->optionsAmong([$value])[$value] ?? $value;

        return $this->render('@bazar/fields/select_entry.twig', [
            'value' => $value,
            'label' => $label,
            'entryUrl' => $entryUrl,
        ]);
    }

    public function getOptions()
    {
        return $this->getEntriesOptions();
    }

    /**
     * check if the current class is EnumEntry.
     */
    public function isEnumEntryField(): bool
    {
        return true;
    }
}
