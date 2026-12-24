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
use YesWiki\Content\Service\ConditionsChecker;
use YesWiki\Content\Service\FormPropertiesService;

/** What an application needs to ask for a new entry: the forms the signed-in person may add to, and the fields of each. */
class EntryForms
{
    private const INPUTS = ['number' => 'number', 'range' => 'number', 'date' => 'date', 'email' => 'email', 'url' => 'url', 'color' => 'color'];

    public function __construct(
        private readonly ContentFiles $files,
        private readonly FieldProperties $properties,
        private readonly FormPropertiesService $formProperties,
        private readonly ConditionsChecker $conditions,
        private readonly FileNames $names,
    ) {
    }

    /** @return list<array{folder: string, label: string, title: ?string, body: ?string, complete: bool, fields: list<array<string, mixed>>}> */
    public function all(): array
    {
        $forms = [];
        foreach ($this->files->folders() as $folder => $form) {
            if ($folder !== ContentFiles::PAGES && $this->files->mayCreateIn($form)) {
                $forms[] = $this->describe((string)$folder, $form);
            }
        }
        usort($forms, static fn (array $one, array $other): int => EnumField::naturalCompare($one['label'], $other['label']));

        return $forms;
    }

    /**
     * @param array<string, mixed> $form
     *
     * @return array{folder: string, label: string, title: ?string, body: ?string, complete: bool, fields: list<array<string, mixed>>} `complete` is false when a required field can only be filled on the wiki
     */
    private function describe(string $folder, array $form): array
    {
        $hidden = $this->conditions->hiddenPropertyNames($form, []);
        $fields = [];
        $complete = true;
        foreach ($this->files->fieldsOf($form) as $name => $field) {
            if (!$field->canEdit([])) {
                continue;
            }
            $required = $field->isRequired() && !in_array($name, $hidden, true);
            if ($this->properties->supports($field)) {
                $fields[] = ['name' => $name, 'required' => $required] + $this->input($field);
            } elseif ($required) {
                $complete = false;
            }
        }

        return [
            'folder' => ContentFiles::FORMS . '/' . $folder,
            'label' => self::text($form['label'] ?? '') ?: $folder,
            'title' => $this->formProperties->titleFieldName($form),
            'body' => $this->files->bodyField($folder, $form),
            'complete' => $complete,
            'fields' => $fields,
        ];
    }

    /** @return array{label: string, hint: string, type: string, accept: string, max: int, default: string|list<string>, choices: list<array{value: string, label: string}>} */
    private function input(BazarField $field): array
    {
        $default = (string)$field->getDefault();
        if ($field instanceof DateField && $default !== '') {
            $day = strtotime($default === '1' ? 'today' : $default);
            $default = $day === false ? '' : date('Y-m-d', $day);
        }

        return [
            'label' => self::text($field->getLabel()) ?: (string)$field->getPropertyName(),
            'hint' => self::text($field->getHint()),
            'type' => match (true) {
                $field instanceof TagsField => 'tags',
                $field instanceof EnumField => FieldProperties::holdsSeveral($field) ? 'several' : 'one',
                $field instanceof DateField => 'date',
                $field instanceof EmailField => 'email',
                $field instanceof LinkField => 'url',
                $field instanceof TextareaField => 'long',
                $field instanceof ImageField => 'image',
                $field instanceof FileField => 'file',
                $field instanceof TextField => self::INPUTS[$field->getType()] ?? 'text',
                default => 'text',
            },
            'accept' => match (true) {
                $field instanceof ImageField => 'image/*',
                $field instanceof FileField => implode(',', $field->getAuthorizedExts()),
                default => '',
            },
            'max' => $field instanceof EnumField || $field instanceof DateField || $field instanceof FileField ? 0 : (int)$field->getMaxChars(),
            'default' => $this->properties->toProperty($field, $default),
            'choices' => $field instanceof EnumField && !$field instanceof TagsField ? $this->choices($field) : [],
        ];
    }

    /** @return list<array{value: string, label: string}> each choice as a file's property writes it, and as people read it */
    private function choices(EnumField $field): array
    {
        $choices = [];
        foreach ($field->getOptions() as $key => $label) {
            $choices[] = ['value' => $field->isEnumEntryField() ? '[[' . $this->names->nameOf((string)$key) . ']]' : (string)$key, 'label' => self::text($label)];
        }

        return $choices;
    }

    private static function text(mixed $html): string
    {
        return is_scalar($html) ? trim(html_entity_decode(strip_tags((string)$html), ENT_QUOTES | ENT_HTML5)) : '';
    }
}
