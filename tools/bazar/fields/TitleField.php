<?php

namespace YesWiki\Bazar\Field;

use Psr\Container\ContainerInterface;
use YesWiki\Bazar\Service\FormManager;
use YesWiki\Core\Service\HtmlPurifierService;

/**
 * Generate a title based on other values from the entry
 * titre***{{bf_nom}} - {{bf_prenom}} - {{listeListeOuiNon}} - {{checkboxListePartenaires}}***, or {{bf_nom|initial}} for its first letter.
 *
 * @Field({"titre"})
 */
class TitleField extends BazarField
{
    protected $titleTemplate;

    protected const FIELD_TITLE_TEMPLATE = 1;

    public function __construct(array $values, ContainerInterface $services)
    {
        parent::__construct($values, $services);

        $this->propertyName = 'bf_titre';
        $this->titleTemplate = $values[self::FIELD_TITLE_TEMPLATE];
    }

    protected function renderInput($entry)
    {
        return $this->render('@bazar/inputs/title.twig', [
            'titleTemplate' => $this->titleTemplate,
        ]);
    }

    public function formatValuesBeforeSave($entry)
    {
        $dirtyHtml = $this->titleTemplate; // $this->getValue($entry);

        $value = $this->getService(HtmlPurifierService::class)->cleanHTML($dirtyHtml);
        $formManager = $this->getService(FormManager::class);

        // TODO improve import detection
        if (!isset($GLOBALS['_BAZAR_']['provenance']) || $GLOBALS['_BAZAR_']['provenance'] !== 'import') {
            preg_match_all('#{{(.*)}}#U', $value, $matches);
            $formId = $entry['id_typeannonce'] ?? null;
            foreach ($matches[1] as $placeholder) {
                [$fieldName, $modifier] = array_pad(array_map('trim', explode('|', $placeholder, 2)), 2, '');
                $field = $formManager->findFieldFromNameOrPropertyName($fieldName, $formId);
                if ($field instanceof EnumField || $field instanceof FileField) {
                    $fieldValue = $field->getValue($entry);
                    if ($field instanceof CheckboxField) {
                        // get first value instead of keys
                        $formattedValue = $field->formatValuesBeforeSave($entry)[$field->getPropertyName()];
                        $fieldValues = $field->getValues([$field->getPropertyName() => $formattedValue]);
                        $replacement = $field->getOptions()[$fieldValues[0] ?? null] ?? '';
                    } elseif ($field instanceof TagsField) {
                        // get first value instead of keys
                        $fieldValues = explode(',', $fieldValue);
                        $replacement = trim($fieldValues[0]) ?? '';
                    } elseif ($field instanceof EnumField) {
                        // get value instead of key
                        $replacement = $field->getOptions()[$fieldValue] ?? '';
                    } elseif ($field instanceof ImageField) {
                        $filenameKey = 'filename-' . $field->getPropertyName();
                        if (!empty($this->getRequest()->request->get($filenameKey))) {
                            $replacement = sanitizeFilename($this->getRequest()->request->get($filenameKey));
                            if (empty($replacement)) {
                                $replacement = 'image';
                            }
                        } elseif (!empty($fieldValue)) {
                            $replacement = $fieldValue;
                        } else {
                            $replacement = 'image';
                        }
                    } elseif ($field instanceof FileField) {
                        if (!empty($_FILES[$field->getPropertyName()]['name'])) {
                            $replacement = sanitizeFilename($_FILES[$field->getPropertyName()]['name']);
                            if (empty($replacement)) {
                                $replacement = 'file';
                            }
                        } elseif (!empty($fieldValue)) {
                            $replacement = $fieldValue;
                        } else {
                            $replacement = 'file';
                        }
                    } else {
                        $replacement = $fieldValue;
                    }
                    $value = str_replace('{{' . $placeholder . '}}', $this->modified((string)$replacement, $modifier), $value);
                } elseif (isset($entry[$fieldName])) {
                    $value = str_replace('{{' . $placeholder . '}}', $this->modified((string)$entry[$fieldName], $modifier), $value);
                }
            }
            $value = trim(preg_replace(['#{{.*}}#U', '/\s+/u'], ['', ' '], $value));
        }

        // Generate an ID for the entry based on the title
        $entry['id_fiche'] = (isset($entry['id_fiche']) ? $entry['id_fiche'] : genere_nom_wiki($value));

        return [$this->propertyName => $value, 'id_fiche' => $entry['id_fiche']];
    }

    /** A value as a modifier of the title template asks: {{bf_nom|initial}} gives the first letter followed by a dot. */
    protected function modified(string $value, string $modifier): string
    {
        $value = trim($value);
        if ($modifier === 'initial') {
            return $value === '' ? '' : mb_strtoupper(mb_substr(preg_replace('/^[^\p{L}\p{N}]+/u', '', $value) ?: $value, 0, 1)) . '.';
        }

        return $value;
    }

    protected function renderStatic($entry)
    {
        return $this->render('@bazar/fields/title.twig', [
            'value' => $this->getValue($entry),
        ]);
    }
}
