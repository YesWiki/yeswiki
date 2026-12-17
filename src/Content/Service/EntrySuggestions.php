<?php

namespace YesWiki\Content\Service;

use YesWiki\Content\Exception\EntryValidationException;
use YesWiki\Content\Field\BazarField;
use YesWiki\Content\Field\CheckboxField;
use YesWiki\Content\Field\FileField;

/** The part of an entry form whose values wait for a decision: what was changed, and the suggestion it becomes. */
class EntrySuggestions
{
    /** The posted revision the form was opened on. */
    public const BASE_FIELD = 'suggestion_base';

    public function __construct(
        private readonly Suggestions $suggestions,
        private readonly PageManager $pages,
    ) {
    }

    /**
     * @param array<string, mixed> $form
     *
     * @return array<string, BazarField> the fields the current person suggests rather than writes, by the key they store under
     */
    public function fields(string $tag, array $form): array
    {
        $found = [];
        foreach ($form['prepared'] ?? [] as $field) {
            if ($field instanceof BazarField && $field->canSuggest(['tag' => $tag])) {
                $found[(string)$field->getPropertyName()] = $field;
            }
        }

        return $found;
    }

    /**
     * The values posted for those fields that differ from the revision the form was opened on, formatted as a direct edit stores them.
     *
     * @param array<string, BazarField> $fields
     * @param array<string, mixed>      $posted
     *
     * @return array<string, mixed>
     */
    public function changes(string $tag, array $fields, array $posted, int $base): array
    {
        $opened = $this->openedOn($tag, $base)['body'];
        $earlier = $this->suggestions->mine($tag)['fields'] ?? [];
        $changes = [];
        foreach ($fields as $name => $field) {
            if ($field instanceof FileField && !empty($_FILES[$name]['name'])) {
                throw new EntryValidationException(_t('UPLOAD_NOT_IN_SUGGESTION'));
            }
            if (!SuggestedFields::isPosted($field, $posted)) {
                if ($field instanceof FileField && isset($earlier[$name])) {
                    $changes[$name] = $earlier[$name]['to'];
                }
                continue;
            }
            $raw = $posted[$name] ?? null;
            if (is_string($raw) && stripos($raw, 'data:image/') !== false && stripos((string)json_encode($opened[$name] ?? ''), 'data:image') === false) {
                throw new EntryValidationException(_t('UPLOAD_NOT_IN_SUGGESTION'));
            }
            $value = SuggestedFields::storedValue($field, $tag, $posted);
            $stored = $opened[$name] ?? null;
            if ($field->holdsTheSame($stored, $value)) {
                continue;
            }
            if (is_string($stored) && !$field instanceof CheckboxField
                && $field->holdsTheSame(SuggestedFields::storedValue($field, $tag, [$name => $stored]), $value)) {
                continue;
            }
            $changes[$name] = $value;
        }

        return $changes;
    }

    /**
     * What was posted, without those fields and the helper inputs they come with.
     *
     * @param array<string, BazarField> $fields
     * @param array<string, mixed>      $posted
     *
     * @return array<string, mixed>
     */
    public function without(array $fields, array $posted): array
    {
        foreach (array_keys($fields) as $name) {
            foreach (['', CheckboxField::FROM_FORM_ID, '_allday', '_hour', '_minutes', '_url'] as $suffix) {
                unset($posted[$name . $suffix]);
            }
            unset($posted['oldimage_' . $name]);
        }

        return $posted;
    }

    /**
     * @param array<string, BazarField>                    $fields
     * @param array<string, array{from: mixed, to: mixed}> $suggested
     *
     * @return array<string, array{from: mixed, to: mixed}> the suggested values of those fields only
     */
    public function only(array $fields, array $suggested): array
    {
        return array_intersect_key($suggested, $fields);
    }

    /**
     * Stores the changes as the person's suggestion, or takes their earlier one back when every value returned to its start.
     *
     * @param array<string, BazarField> $fields
     * @param array<string, mixed>      $changes
     *
     * @return string what to tell them
     */
    public function send(string $tag, array $fields, array $changes, int $base): string
    {
        if ($changes === []) {
            if ($this->suggestions->mine($tag) !== null && $this->suggestions->withdraw($tag)) {
                return _t('SUGGESTION_WITHDRAWN') . ' ';
            }

            return $this->suggestions->mayDecide($tag) ? '' : _t('SUGGESTION_NO_CHANGE');
        }
        $opened = $this->openedOn($tag, $base);
        $suggested = $opened['body'];
        foreach ($changes as $name => $value) {
            if ($value === null) {
                unset($suggested[$name]);
            } else {
                $suggested[$name] = $value;
            }
        }
        try {
            $this->suggestions->save($tag, $opened['body'], $suggested, $opened['id']);
        } catch (\RuntimeException $busy) {
            throw new EntryValidationException($busy->getMessage());
        }

        return _t('SUGGESTION_ENTRY_SENT', ['fields' => $this->labels(array_intersect_key($fields, $changes))]);
    }

    /**
     * What to say about the fields a save published.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function published(array $form, array $before, array $after): string
    {
        $changed = [];
        foreach ($form['prepared'] ?? [] as $field) {
            $name = $field instanceof BazarField ? (string)$field->getPropertyName() : '';
            if ($name !== '' && $field->canEdit(['tag' => $after['tag'] ?? '']) && !$field->holdsTheSame($before[$name] ?? null, $after[$name] ?? null)) {
                $changed[$name] = $field;
            }
        }

        return $changed === [] ? '' : _t('SUGGESTION_ENTRY_PUBLISHED', ['fields' => $this->labels($changed)]);
    }

    /** @param array<string, BazarField> $fields */
    private function labels(array $fields): string
    {
        return implode(', ', array_map(
            static fn (BazarField $field): string => trim(strip_tags((string)$field->getLabel())) ?: (string)$field->getPropertyName(),
            $fields
        ));
    }

    /** @return array{id: int, body: array<string, mixed>} the revision the form was opened on, or the current one */
    private function openedOn(string $tag, int $base): array
    {
        $opened = $base > 0 ? $this->pages->getById($base, true) : null;
        if (($opened['tag'] ?? null) !== $tag) {
            $opened = $this->pages->getOne($tag, null, true, true);
        }

        return ['id' => (int)($opened['id'] ?? 0), 'body' => $opened['body'] ?? []];
    }
}
