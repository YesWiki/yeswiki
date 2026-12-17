<?php

namespace YesWiki\Content\Service;

use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Field\BazarField;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Search\Service\TagsManager;

/** What a reviewer sees of a suggestion, and what their decision publishes. */
class SuggestionReview
{
    public const ACCEPTED = 'accepted';
    public const REFUSED = 'refused';
    /** Already decided or withdrawn. */
    public const GONE = 'gone';
    /** Its author changed it since it was shown. */
    public const CHANGED = 'changed';
    /** The page changed, on a ticked field, since it was shown. */
    public const CONFLICT = 'conflict';

    public function __construct(
        private readonly Suggestions $suggestions,
        private readonly PageManager $pages,
        private readonly SuggestedFields $fields,
        private readonly SuggestedFiles $files,
        private readonly FileManager $fileManager,
        private readonly UrlFormatter $urls,
        private readonly EntryManager $entries,
        private readonly HibernationService $hibernation,
    ) {
    }

    /**
     * The suggested fields the reviewer may read, beside what the Content says now. Values are plain text for a template to escape; `diff` and `input` are HTML, already escaped.
     *
     * @param array{by: string, fields: array<string, array{from: mixed, to: mixed}>} $suggestion
     * @param array<string, mixed>                                                    $posted     what the reviewer had typed, when their decision failed
     *
     * @return array{revision: int, decidable: bool, fields: list<array{name: string, label: string, gone: bool, locked: bool, conflict: bool, editable: bool, multiline: bool, from: string, current: string, to: string, diff: string, input: string, files: list<array{name: string, url: string, image: bool}>}>}
     */
    public function show(string $tag, array $suggestion, array $posted = []): array
    {
        $page = $this->pages->getOne($tag, null, false, true);
        $isEntry = $this->fields->isEntry($tag);
        $shown = [];
        foreach ($suggestion['fields'] as $name => $change) {
            $name = (string)$name;
            if (!$this->fields->isReadable($tag, $name)) {
                continue;
            }
            $gone = $this->fields->isGone($tag, $name);
            $locked = !$gone && !$this->fields->isDecidable($tag, $name);
            $field = $this->fields->field($tag, $name);
            $current = $page['body'][$name] ?? null;
            $currentText = $gone ? '' : SuggestedFields::asText($field, $current);
            $suggested = $gone ? '' : SuggestedFields::asText($field, $change['to']);
            $input = '';
            if ($isEntry && $field !== null && !$locked) {
                $entry = ['tag' => $tag] + Suggestions::applied($page['body'] ?? [], [$name => $change]);
                $input = (string)$field->renderInputIfPermitted(SuggestedFields::isPosted($field, $posted) ? array_merge($entry, $posted) : $entry);
            }
            $shown[] = [
                'name' => $name,
                'label' => $this->label($tag, $name),
                'gone' => $gone,
                'locked' => $locked,
                'conflict' => !$gone && !self::same($field, $current, $change['from']) && !self::same($field, $current, $change['to']),
                'editable' => !$isEntry && !$locked && $this->isEditable($tag, $name, $change['to']),
                'multiline' => $name === PageBody::CONTENT || str_contains($suggested, "\n") || mb_strlen($suggested) > 100,
                'from' => $gone ? '' : SuggestedFields::asText($field, $change['from']),
                'current' => $currentText,
                'to' => $suggested,
                'diff' => DiffService::textDiff($currentText, $suggested),
                'input' => $input,
                'files' => $gone ? [] : $this->filesIn($tag, $suggestion['by'], [$name => $change]),
            ];
        }

        return ['revision' => (int)($page['id'] ?? 0), 'decidable' => $this->fields->concern($tag, $suggestion['fields']), 'fields' => $shown];
    }

    /**
     * @param array<string, array{from: mixed, to: mixed}> $fields
     *
     * @return list<array{name: string, url: string, image: bool}> the waiting files these fields show
     */
    private function filesIn(string $tag, string $by, array $fields): array
    {
        return array_map(function (string $file): array {
            $entry = $this->fileManager->getOne($file) ?? [];
            $name = (string)($entry['original_filename'] ?? $file);

            return [
                'name' => $name,
                'url' => $this->urls->href('', 'api/files/' . rawurlencode($file) . '/download', null, false),
                'image' => FileManager::familyOf((string)($entry['mime_type'] ?? ''), $name) === 'image',
            ];
        }, $this->files->in($tag, $by, $fields));
    }

    /**
     * Whether the reviewer may read at least one of the suggested fields.
     *
     * @param array{fields: array<string, array{from: mixed, to: mixed}>} $suggestion
     */
    public function isVisible(string $tag, array $suggestion): bool
    {
        foreach (array_keys($suggestion['fields']) as $name) {
            if ($this->fields->isReadable($tag, (string)$name)) {
                return true;
            }
        }

        return false;
    }

    /** What a field is called on the screen of this Content. */
    public function label(string $tag, string $name): string
    {
        $label = trim(strip_tags((string)$this->fields->field($tag, $name)?->getLabel()));

        return $label !== '' ? $label : $name;
    }

    /**
     * Publishes the ticked fields in one revision, or refuses when none is, and closes the suggestion. Fields the reviewer may not write stay pending.
     *
     * @param int                  $version  the version of the suggestion the reviewer read
     * @param int                  $revision the revision of the page they compared it with
     * @param list<string>         $ticked
     * @param array<string, mixed> $posted   the whole form, with the values as the reviewer left them
     *
     * @return self::ACCEPTED|self::REFUSED|self::GONE|self::CHANGED|self::CONFLICT
     */
    public function decide(string $tag, string $id, int $version, int $revision, array $ticked, array $posted, string $message): string
    {
        if ($this->hibernation->isWikiHibernated()) {
            throw new \RuntimeException(_t('WIKI_IN_HIBERNATION'));
        }
        if (!$this->suggestions->mayDecide($tag)) {
            throw new \RuntimeException(_t('SUGGESTIONS_NOT_ALLOWED'));
        }

        return $this->suggestions->locked($tag, function () use ($tag, $id, $version, $revision, $ticked, $posted, $message): string {
            $suggestion = $this->pending($tag, $id);
            if ($suggestion === null) {
                return self::GONE;
            }
            if ($suggestion['version'] !== $version) {
                return self::CHANGED;
            }
            if (!$this->fields->concern($tag, $suggestion['fields'])) {
                throw new \RuntimeException(_t('SUGGESTIONS_NOT_ALLOWED'));
            }
            $isMine = fn (string|int $name): bool => $this->fields->isDecidable($tag, (string)$name);
            $rest = array_filter($suggestion['fields'], fn (string|int $name): bool => !$isMine($name) && !$this->fields->isGone($tag, (string)$name), ARRAY_FILTER_USE_KEY);
            $sent = $this->files->in($tag, $suggestion['by'], $suggestion['fields']);
            $fields = array_filter(array_intersect_key($suggestion['fields'], array_flip($ticked)), $isMine, ARRAY_FILTER_USE_KEY);
            if ($fields === []) {
                $this->suggestions->close($tag, $suggestion, [], false, $message, $rest);
                $this->files->delete(array_values(array_diff($sent, $this->files->in($tag, $suggestion['by'], $rest))));

                return self::REFUSED;
            }

            $page = $this->pages->getOne($tag, null, false, true);
            if ($page === null) {
                return self::GONE;
            }
            $compared = $this->pages->getById($revision, true);
            $isEntry = $this->fields->isEntry($tag);
            $texts = is_array($posted['texts'] ?? null) ? array_filter($posted['texts'], 'is_string') : [];
            $corrected = false;
            foreach ($fields as $name => $change) {
                $name = (string)$name;
                $field = $this->fields->field($tag, $name);
                if (($compared['tag'] ?? null) !== $tag || !self::same($field, $page['body'][$name] ?? null, $compared['body'][$name] ?? null)) {
                    return self::CONFLICT;
                }
                if ($isEntry) {
                    $value = $field !== null && SuggestedFields::isPosted($field, $posted) ? SuggestedFields::storedValue($field, $tag, $posted) : $change['to'];
                    if (!self::same($field, $value, $change['to'])) {
                        $fields[$name] = ['from' => $change['from'], 'to' => $value];
                        $corrected = true;
                    }
                    continue;
                }
                $text = isset($texts[$name]) ? self::tidy($texts[$name]) : null;
                if ($text !== null && $this->isEditable($tag, $name, $change['to']) && $text !== self::tidy(SuggestedFields::asText(null, $change['to']))) {
                    $fields[$name] = ['from' => $change['from'], 'to' => $this->corrected($tag, $name, $text)];
                    $corrected = true;
                }
            }

            $published = $this->files->in($tag, $suggestion['by'], $fields);
            $left = array_diff($sent, $published, $this->files->in($tag, $suggestion['by'], $rest));
            try {
                $this->files->open($published, $tag);
                if ($isEntry) {
                    $this->entries->publishSuggestion($tag, $fields, $suggestion['by'], $corrected);
                } elseif ($this->pages->saveSuggestion($tag, Suggestions::applied($page['body'], $fields), $suggestion['by'], $corrected) !== 0) {
                    throw new \RuntimeException(_t('SUGGESTIONS_NOT_ALLOWED'));
                }
            } catch (\Throwable $failed) {
                $this->files->close($published, $tag, $suggestion['by']);
                throw $failed;
            }
            $this->suggestions->close($tag, $suggestion, array_map('strval', array_keys($fields)), $corrected, $message, $rest);
            $this->files->delete(array_values($left));

            return self::ACCEPTED;
        });
    }

    /** @return array{id: string, by: string, created: int, updated: int, base: int, version: int, fields: array<string, array{from: mixed, to: mixed}>}|null */
    public function pending(string $tag, string $id): ?array
    {
        foreach ($this->suggestions->of($tag) as $suggestion) {
            if ($suggestion['id'] === $id) {
                return $suggestion;
            }
        }

        return null;
    }

    /** What the page stores for a text the reviewer corrected, formatted by its field as the editor does. */
    private function corrected(string $tag, string $name, string $text): mixed
    {
        if ($name === PageBody::CONTENT) {
            return $text;
        }
        if ($text === '') {
            return null;
        }
        if ($name === PageBody::KEYWORDS) {
            return TagsManager::parseList($text);
        }

        return $this->fields->field($tag, $name)?->formatValuesBeforeSaveIfEditable(['tag' => $tag, $name => $text])[$name] ?? $text;
    }

    /** Whether the reviewer may retype the value: prose and keywords, whose every text is valid. */
    private function isEditable(string $tag, string $name, mixed $value): bool
    {
        return $name === PageBody::CONTENT
            || $name === PageBody::KEYWORDS
            || (($value === null || is_string($value)) && $this->fields->field($tag, $name)?->translatesValue() === true);
    }

    private static function same(?BazarField $field, mixed $one, mixed $other): bool
    {
        if ($field !== null) {
            return $field->holdsTheSame($one, $other);
        }
        $comparable = static fn (mixed $value): mixed => is_string($value) ? self::tidy($value) : $value;

        return PageBody::equals(['value' => $comparable($one)], ['value' => $comparable($other)]);
    }

    private static function tidy(string $text): string
    {
        return rtrim(str_replace("\r", '', $text));
    }
}
