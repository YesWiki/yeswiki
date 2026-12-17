<?php

namespace YesWiki\Content\Service;

use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Field\BazarField;
use YesWiki\Content\Field\CheckboxField;
use YesWiki\Content\Field\EnumField;
use YesWiki\Content\Field\FileField;
use YesWiki\Content\Field\MapField;

/** The form fields behind the names a suggestion holds: who may read or decide them, and how their values read. */
class SuggestedFields
{
    public function __construct(
        private readonly ContentTypeResolver $types,
        private readonly PageManager $pages,
    ) {
    }

    public function field(string $tag, string $name): ?BazarField
    {
        foreach ($this->types->formForEditing($tag)['prepared'] ?? [] as $field) {
            if ($field instanceof BazarField && $field->getPropertyName() === $name) {
                return $field;
            }
        }

        return null;
    }

    /** Whether an entry's form has lost this field since it was suggested. */
    public function isGone(string $tag, string $name): bool
    {
        return $this->isEntry($tag) && $this->field($tag, $name) === null;
    }

    public function isEntry(string $tag): bool
    {
        return $this->pages->typeOf($tag) === PageType::ENTRY;
    }

    /** Whether the current person may know of a suggestion on this field. */
    public function isReadable(string $tag, string $name): bool
    {
        return $this->field($tag, $name)?->canRead(['tag' => $tag]) ?? true;
    }

    /** Whether the current person, who may write the Content, may also write this field. */
    public function isDecidable(string $tag, string $name): bool
    {
        $field = $this->field($tag, $name);

        return $field === null ? !$this->isEntry($tag) : $field->canEdit(['tag' => $tag]);
    }

    /**
     * Whether the current person has something to decide among these fields.
     *
     * @param array<string, mixed> $fields
     */
    public function concern(string $tag, array $fields): bool
    {
        foreach (array_keys($fields) as $name) {
            if ($this->isDecidable($tag, (string)$name) || $this->isGone($tag, (string)$name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a form was posted with this field in it, even left empty; a file field only counts when another file was chosen.
     *
     * @param array<string, mixed> $posted
     */
    public static function isPosted(BazarField $field, array $posted): bool
    {
        $name = (string)$field->getPropertyName();
        if ($field instanceof FileField) {
            return trim((string)($posted[$name . '_url'] ?? '')) !== '';
        }

        return array_key_exists($name, $posted) || array_key_exists($name . CheckboxField::FROM_FORM_ID, $posted);
    }

    /**
     * The posted value of a field, as a direct edit stores it.
     *
     * @param array<string, mixed> $posted
     */
    public static function storedValue(BazarField $field, string $tag, array $posted): mixed
    {
        return $field->formatValuesBeforeSave(['tag' => $tag] + $posted)[(string)$field->getPropertyName()] ?? null;
    }

    /** A stored value in plain text: the labels of chosen options rather than their keys. */
    public static function asText(?BazarField $field, mixed $value): string
    {
        if ($field instanceof EnumField && is_string($value)) {
            $options = $field->getOptions();
            $keys = $field->getValueStructure()[(string)$field->getPropertyName()]['_mode_'] ?? '';
            $chosen = $keys === 'multiple' ? array_map('trim', explode(',', $value)) : [$value];

            return implode(', ', array_map(static fn (string $key): string => trim(strip_tags((string)($options[$key] ?? $key))), $chosen));
        }
        if ($field instanceof MapField && is_array($value)) {
            return implode("\n", array_filter([
                trim(($value['latitude'] ?? '') . ', ' . ($value['longitude'] ?? ''), ', '),
                (string)($value['geometries'] ?? ''),
            ]));
        }
        if (is_array($value)) {
            return array_is_list($value) && array_filter($value, 'is_scalar') === $value
                ? implode(', ', array_map('strval', $value))
                : (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        }

        return is_scalar($value) ? (string)$value : '';
    }
}
