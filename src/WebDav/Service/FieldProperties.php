<?php

namespace YesWiki\WebDav\Service;

use YesWiki\Content\Field\BazarField;
use YesWiki\Content\Field\DateField;
use YesWiki\Content\Field\EmailField;
use YesWiki\Content\Field\EnumField;
use YesWiki\Content\Field\FileField;
use YesWiki\Content\Field\ImageField;
use YesWiki\Content\Field\LinkField;
use YesWiki\Content\Field\TagsField;
use YesWiki\Content\Field\TextareaField;
use YesWiki\Content\Field\TextField;
use YesWiki\Content\Service\FileManager;

/** Turns what a form field stores into a property of a Markdown file, and back. */
class FieldProperties
{
    private const SUPPORTED = [TextField::class, TextareaField::class, DateField::class, EnumField::class, LinkField::class, EmailField::class, FileField::class];

    public function __construct(private readonly FileNames $names, private readonly AttachedFiles $attached)
    {
    }

    public function supports(BazarField $field): bool
    {
        return !empty($field->getPropertyName())
            && array_filter(self::SUPPORTED, static fn (string $class): bool => $field instanceof $class) !== [];
    }

    /** @return string|list<string> */
    public function toProperty(BazarField $field, mixed $stored): string|array
    {
        if ($field instanceof EnumField) {
            $values = array_map(fn (string $value): string => $field->isEnumEntryField() ? '[[' . $this->names->nameOf($value) . ']]' : $value, self::listOf($stored));

            return self::holdsSeveral($field) ? $values : implode(',', $values);
        }
        $text = is_scalar($stored) ? (string)$stored : '';
        if ($field instanceof DateField) {
            return self::moment($text, 'Y-m-d\TH:i:s');
        }
        if ($field instanceof FileField) {
            $name = $this->attached->nameAt($text);

            return $name === null ? $text : "[[{$name}]]";
        }

        return $field instanceof TextareaField ? $this->names->linksForFiles($text) : $text;
    }

    /** What the field stores for a property's value, lists joined by commas as an entry holds them. */
    public function toStored(BazarField $field, mixed $property): string
    {
        if ($field instanceof EnumField) {
            return implode(',', array_map(fn (string $value): string => $field->isEnumEntryField() ? $this->names->tagInLink($value) : self::choiceIn($field, $value), self::listOf($property)));
        }
        $text = is_scalar($property) ? (string)$property : '';
        if ($field instanceof DateField) {
            return self::moment($text, 'c');
        }
        if ($field instanceof FileField) {
            return $this->attached->addressIn($text);
        }

        return $field instanceof TextareaField ? $this->names->linksForWiki($text) : $text;
    }

    /** Why the field cannot hold that value as it was typed, null when it can: saving would empty it, or keep what its input refuses. */
    public function problem(BazarField $field, string $stored): ?string
    {
        if ($stored === '') {
            return null;
        }
        if ($field instanceof EnumField) {
            $choices = $field instanceof TagsField || $field->isEnumEntryField() ? [] : $field->getOptions();
            $unknown = $choices === [] ? [] : array_diff(self::listOf($stored), array_map('strval', array_keys($choices)));

            return $unknown === [] ? null : _t('WEBDAV_VALUE_NOT_IN_LIST', ['value' => implode(', ', $unknown), 'choices' => implode(', ', array_keys($choices))]);
        }
        if ($field instanceof DateField) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($stored, 0, 10));

            return $day !== false && $day->format('Y-m-d') === substr($stored, 0, 10) && strtotime($stored) !== false ? null : _t('WEBDAV_VALUE_NOT_A_DATE');
        }
        if ($field instanceof EmailField || $field instanceof LinkField) {
            $kept = $field->formatValuesBeforeSave([$field->getPropertyName() => $stored])[$field->getPropertyName()] ?? '';

            return $kept !== '' ? null : _t($field instanceof EmailField ? 'WEBDAV_VALUE_NOT_AN_EMAIL' : 'WEBDAV_VALUE_NOT_A_LINK');
        }
        if ($field instanceof TextField && $field->isNumeric()) {
            return is_numeric($stored) ? null : _t('WEBDAV_VALUE_NOT_A_NUMBER');
        }
        if ($field instanceof FileField) {
            return $this->fileProblem($field, $stored);
        }
        $most = (int)$field->getMaxChars();

        return $most > 0 && mb_strlen($stored) > $most ? _t('WEBDAV_VALUE_TOO_LONG', ['max' => $most]) : null;
    }

    private function fileProblem(FileField $field, string $stored): ?string
    {
        $isAddress = self::isAddress($stored);
        $name = $this->attached->nameAt($stored) ?? ($isAddress ? basename((string)parse_url($stored, PHP_URL_PATH)) : $stored);
        $extension = FileManager::extensionOf($name);
        if ($extension === '') {
            return $isAddress ? null : _t('WEBDAV_VALUE_NOT_A_FILE');
        }
        if ($field instanceof ImageField) {
            return $isAddress && $this->attached->nameAt($stored) === null || FileManager::familyOf('', $name) === 'image' ? null : _t('WEBDAV_VALUE_NOT_A_PICTURE');
        }
        $accepted = $field->getAuthorizedExts();

        return $accepted === [] || in_array(".{$extension}", $accepted, true) ? null : _t('WEBDAV_VALUE_WRONG_FILE_TYPE', ['types' => implode(', ', $accepted)]);
    }

    /** The file that value names and the wiki does not have yet, null when there is nothing to wait for. */
    public function awaited(BazarField $field, string $stored): ?string
    {
        return $field instanceof FileField && $stored !== '' && !self::isAddress($stored) ? $stored : null;
    }

    private static function isAddress(string $stored): bool
    {
        return preg_match('~^https?://~i', $stored) === 1;
    }

    /** The choice of the list a value names, by its key or by the label people read; the value itself when there is none. */
    private static function choiceIn(EnumField $field, string $value): string
    {
        $choices = $field instanceof TagsField ? [] : $field->getOptions();
        if (isset($choices[$value])) {
            return $value;
        }
        foreach ($choices as $key => $label) {
            if (mb_strtolower(trim((string)$label)) === mb_strtolower($value)) {
                return (string)$key;
            }
        }

        return $value;
    }

    /** Whether a property says what the field already holds, however it is typed or quoted. */
    public function same(mixed $one, mixed $other): bool
    {
        return self::listOf($one, false) === self::listOf($other, false);
    }

    /** A date with its time written in that format, anything else as it is. */
    private static function moment(string $text, string $format): string
    {
        $moment = strlen($text) > 10 ? strtotime($text) : false;

        return $moment === false ? $text : date($format, $moment);
    }

    public static function holdsSeveral(EnumField $field): bool
    {
        return ($field->getValueStructure()[$field->getPropertyName()]['_mode_'] ?? '') === 'multiple';
    }

    /** @return list<string> */
    private static function listOf(mixed $value, bool $splitsCommas = true): array
    {
        $items = is_array($value) ? $value : ($splitsCommas ? explode(',', is_scalar($value) ? (string)$value : '') : [$value]);
        $items = array_map(static fn (mixed $item): string => is_scalar($item) ? trim((string)$item) : '', $items);

        return array_values(array_filter($items, static fn (string $item): bool => $item !== ''));
    }
}
