<?php

namespace YesWiki\WebDav\Service;

use Sabre\DAV\Exception as DavException;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\ServiceUnavailable;
use Symfony\Component\Yaml\Exception\ParseException;
use YesWiki\Content\Entity\ContentTypeSchema;
use YesWiki\Content\Entity\FieldRole;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Entity\Translations;
use YesWiki\Content\Field\BazarField;
use YesWiki\Content\Field\PasswordField;
use YesWiki\Content\Service\ContentTypeResolver;
use YesWiki\Content\Service\EntryCreation;
use YesWiki\Content\Service\EntryLimit;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FieldRoleResolver;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\FormPropertiesService;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\PageOperationsService;
use YesWiki\Content\Service\TagRename;
use YesWiki\Content\Service\Trash;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Exception\SpeaksToTheReader;
use YesWiki\Kernel\Service\CachesTheDatabase;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\WebDav\Entity\ContentFile;

/** Reads and writes pages and entries as Markdown files, with the rights of whoever is signed in. */
class ContentFiles implements CachesTheDatabase
{
    public const PAGES = 'pages';

    public const TAGS = 'tags';
    public const FORMS = 'forms';
    private const GROUPED_SECONDS = 600;

    /** @var array<string, array<string, array<string, mixed>>> what folders() answered, by reader */
    private array $folders = [];

    public function __construct(
        private readonly DbService $db,
        private readonly PageManager $pages,
        private readonly EntryManager $entries,
        private readonly FormManager $forms,
        private readonly FormPropertiesService $formProperties,
        private readonly FieldRoleResolver $roles,
        private readonly EntryCreation $creation,
        private readonly EntryLimit $limit,
        private readonly PageOperationsService $operations,
        private readonly Trash $trash,
        private readonly AclService $acls,
        private readonly AuthenticationService $authentication,
        private readonly HibernationService $hibernation,
        private readonly Frontmatter $frontmatter,
        private readonly FieldProperties $properties,
        private readonly FileNames $names,
        private readonly AttachedFiles $attached,
        private readonly ReadableRows $rows,
        private readonly TagRename $renames,
    ) {
    }

    public function startNewRequest(): void
    {
        $this->folders = [];
    }

    /** @return array<string, array<string, mixed>> the form of each folder the signed-in person may read, by folder name */
    public function folders(): array
    {
        $reader = $this->authentication->getLoggedUserName();
        if (isset($this->folders[$reader])) {
            return $this->folders[$reader];
        }
        $folders = [self::PAGES => $this->forms->getByContentType(PageType::PAGE) ?? ['prepared' => []]];
        foreach ($this->forms->getAll() as $form) {
            $tag = (string)($form['tag'] ?? '');
            if ($tag !== '' && !ContentTypeSchema::isBuiltIn($form[ContentTypeSchema::CONTENT_TYPE] ?? null) && $this->acls->hasAccess('read', $tag)) {
                $folders += [$tag => $form];
            }
        }

        return $this->folders[$reader] = $folders;
    }

    /** @return list<ContentFile> */
    public function all(string $folder): array
    {
        $form = $folder === self::PAGES ? null : (string)$this->folders()[$folder]['id'];
        $rows = $form === null
            ? $this->rows->ofType(PageType::PAGE)
            : $this->rows->ofType(PageType::ENTRY, " AND {$this->db->jsonExtract('body', '$.form_id')} = ?", [$form]);

        return array_values(array_filter(array_map(fn (array $row): ?ContentFile => $this->fileOf($folder, $row), $rows)));
    }

    /** The file of that name in the folder, null when there is none the signed-in person may read. */
    public function find(string $folder, string $fileName): ?ContentFile
    {
        if (!str_ends_with($fileName, FileNames::EXTENSION)) {
            return null;
        }
        $file = $this->current($folder, $this->names->tagOf(substr($fileName, 0, -strlen(FileNames::EXTENSION))));

        return $file !== null && $this->acls->hasAccess('read', $file->tag) ? $file : null;
    }

    public function fileName(string $tag): string
    {
        return $this->names->nameOf($tag) . FileNames::EXTENSION;
    }

    /** The file as this person last sent it, as long as nobody changed the Content since; otherwise as the wiki writes it. Some clients delete a file that comes back different. */
    public function read(ContentFile $file): string
    {
        $notes = $this->names->notes($file->tag);

        return isset($notes['sent']) && $this->isTheirs($file, $notes) ? (string)$notes['sent'] : $this->render($file);
    }

    private function render(ContentFile $file): string
    {
        $form = $this->folders()[$file->folder];
        $bodyField = $this->bodyField($file->folder, $form);
        $entry = ['tag' => $file->tag] + $file->body;
        $properties = [];
        foreach ($this->fieldsOf($form) as $name => $field) {
            if ($name === $bodyField || !$this->properties->supports($field) || !$field->canRead($entry)) {
                continue;
            }
            $property = $this->properties->toProperty($field, $entry[$name] ?? null);
            if ($file->folder !== self::PAGES || !in_array($property, ['', []], true)) {
                $properties[self::propertyOf($file->folder, $name)] = $property;
            }
        }

        return $this->frontmatter->join($properties + (array)($this->names->notes($file->tag)['extra'] ?? []), $this->bodyText($file->folder, $form, $bodyField, $entry));
    }

    /** Saves a file over what the wiki holds; its etag. */
    public function write(ContentFile $file, string $text): ?string
    {
        $this->refuseWhileHibernated();
        if (!$this->acls->hasAccess('write', $file->tag)) {
            throw new Forbidden(_t('BAZ_ERROR_EDIT_UNAUTHORIZED'));
        }
        if ($text === $file->get() && $this->names->missing($file->tag) === []) {
            return $file->getETag();
        }
        $form = $this->folders()[$file->folder];
        [$changes, $extra, $missing] = $this->changesIn($file->folder, $form, $text, $file);
        $grouped = $this->continuesTheLastSync($file);
        if ($changes !== []) {
            $this->spoken(fn () => $file->folder === self::PAGES
                ? $this->savePage($file->tag, $changes + $file->body)
                : $this->entries->update($file->tag, $this->withoutPasswords($form, $changes + ['updated_at' => null] + $file->body), false, true, !$grouped));
        }
        $this->names->note($file->tag, ['extra' => $extra, 'missing' => $missing]);

        return $this->afterSaving($file->folder, $file->tag, $text, $file, $grouped);
    }

    /** Points the pages that show that file at it, now that the wiki has it; one that cannot be saved is left for its next save. */
    public function completeLinksTo(string $name): void
    {
        foreach ($this->names->tagsMissing(FileNames::normalized($name)) as $tag) {
            foreach (array_keys($this->folders()) as $folder) {
                $file = $this->current((string)$folder, $tag);
                if ($file !== null && $this->acls->hasAccess('write', $tag)) {
                    try {
                        $this->write($file, $file->get());
                    } catch (DavException) {
                    }
                }
            }
        }
    }

    /** Adds a page or an entry from a new file; its etag. */
    public function create(string $folder, string $fileName, string $text): ?string
    {
        $this->refuseWhileHibernated();
        $name = FileNames::normalized(basename($fileName, FileNames::EXTENSION));
        $slug = FileNames::slug($name);
        if (!str_ends_with($fileName, FileNames::EXTENSION) || str_starts_with($fileName, '.') || $slug === '') {
            throw new Forbidden(_t('WEBDAV_MARKDOWN_ONLY'));
        }
        if ($this->pages->isFormerTag($slug)) {
            throw new BadRequest(_t('RENAME_FORMER_TAG', ['tag' => $slug]));
        }
        $restored = $this->restoreFromTrash($folder, $slug);
        if ($restored !== null) {
            return $this->write($restored, $text);
        }

        $form = $this->folders()[$folder];
        $tag = $this->pages->suggestFreeTag($slug);
        [$changes, $extra, $missing] = $this->changesIn($folder, $form, $text, null);
        if ($folder === self::PAGES) {
            if (!$this->acls->hasAccess('write', $tag)) {
                throw new Forbidden(_t('BAZ_ERROR_EDIT_UNAUTHORIZED'));
            }
            $this->spoken(fn () => $this->savePage($tag, $changes + [PageBody::CONTENT => '']));
        } else {
            $this->refuseNewEntry($form);
            $title = $this->formProperties->titleFieldName($form);
            if ($title !== null && trim((string)($changes[$title] ?? '')) === '') {
                $changes[$title] = $name;
            }
            $this->spoken(fn () => $this->entries->create($form['id'], ['tag' => $tag] + $changes));
        }
        $this->names->note($tag, ['name' => $name === $tag ? null : $name, 'extra' => $extra, 'missing' => $missing]);

        return $this->afterSaving($folder, $tag, $text, null, false);
    }

    /** Gives a file another name, and its Content the tag of that name: the former tag redirects and the history stays. Only for the owner and admins. */
    public function rename(ContentFile $file, string $fileName): void
    {
        $this->refuseWhileHibernated();
        $name = FileNames::normalized(basename($fileName, FileNames::EXTENSION));
        if (!str_ends_with($fileName, FileNames::EXTENSION) || str_starts_with($fileName, '.') || FileNames::slug($name) === '') {
            throw new Forbidden(_t('WEBDAV_MARKDOWN_ONLY'));
        }
        if (!$this->acls->hasAccess('write', $file->tag)) {
            throw new Forbidden(_t('BAZ_ERROR_EDIT_UNAUTHORIZED'));
        }
        if ($name !== $file->tag && $this->pages->typeOf($name) !== null) {
            throw new Conflict(_t('BAZ_ENTRY_TAG_ALREADY_USED', ['tag' => $name]));
        }
        if (self::isConflictCopy($name, basename($file->getName(), FileNames::EXTENSION))) {
            $this->copyAside($file, $fileName);

            return;
        }
        $tag = FileNames::slug($name);
        if ($tag !== $file->tag) {
            $refusal = $this->renames->refusal($file->tag, $tag);
            if ($refusal !== null) {
                throw new Forbidden($refusal);
            }
            $this->renames->rename($file->tag, $tag);
            $this->names->startNewRequest();
        } elseif (!$this->renames->mayRename($tag)) {
            throw new Forbidden(_t('RENAME_NOT_ALLOWED'));
        }
        $this->names->note($tag, ['name' => $name === $tag ? null : $name]);
    }

    /** Whether a client sets the wiki's version aside before sending its own: that makes a copy, so the page people link to is the one that goes on. */
    private static function isConflictCopy(string $name, string $before): bool
    {
        return str_starts_with($name, $before) && stripos(substr($name, strlen($before)), 'conflict') !== false;
    }

    /** Copies a file with its date, which rclone checks after a rename. */
    private function copyAside(ContentFile $file, string $fileName): void
    {
        $this->create($file->folder, $fileName, $file->get());
        $copy = $this->find($file->folder, $fileName);
        if ($copy !== null) {
            $this->db->query("UPDATE {$this->db->prefixTable('pages')} SET time = ? WHERE id = ?", [$file->time, $copy->revision]);
        }
    }

    /** Sends a page or an entry to the trash. */
    public function delete(ContentFile $file): void
    {
        $this->refuseWhileHibernated();
        if (!$this->acls->isAdmin() && !$this->acls->isOwner($file->tag)) {
            throw new Forbidden(_t('DELETEPAGE_NOT_OWNER'));
        }
        $this->operations->delete($file->tag);
    }

    private function current(string $folder, string $tag): ?ContentFile
    {
        $page = $tag === '' ? null : $this->pages->getOne($tag, null, false, true);

        return $page === null ? null : $this->fileOf($folder, $page);
    }

    /** @param array<string, mixed> $page a row of `pages`, its body decoded */
    private function fileOf(string $folder, array $page): ?ContentFile
    {
        $body = $page['body'];
        if ($folder === self::PAGES) {
            if ($page['type'] !== PageType::PAGE) {
                return null;
            }
        } else {
            $body = $this->entries->decode($body) ?? [];
            $published = (string)($body['status'] ?? ContentTypeResolver::PUBLISHED) === ContentTypeResolver::PUBLISHED;
            if ($page['type'] !== PageType::ENTRY || (string)($body['form_id'] ?? '') !== (string)$this->folders()[$folder]['id']
                || (!$published && !$this->acls->isAdmin() && !$this->acls->isOwner((string)$page['tag']))) {
                return null;
            }
        }

        return new ContentFile($this, $folder, (string)$page['tag'], (int)$page['id'], (string)$page['time'], $body);
    }

    /**
     * @param array<string, mixed> $form
     *
     * @return array<string, BazarField> the fields that store something, by the key they store under
     */
    public function fieldsOf(array $form): array
    {
        $fields = [];
        foreach ($form['prepared'] ?? [] as $field) {
            if ($field instanceof BazarField && !empty($field->getPropertyName())) {
                $fields[(string)$field->getPropertyName()] = $field;
            }
        }

        return $fields;
    }

    /** @param array<string, mixed> $form */
    public function bodyField(string $folder, array $form): ?string
    {
        return $folder === self::PAGES ? PageBody::CONTENT : $this->roles->propertyName($form, FieldRole::DESCRIPTION);
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $entry
     */
    private function bodyText(string $folder, array $form, ?string $bodyField, array $entry): string
    {
        $field = $this->fieldsOf($form)[$bodyField ?? ''] ?? null;

        return $bodyField === null || ($field !== null && !$field->canRead($entry)) ? '' : $this->attached->linksForFiles($this->names->linksForFiles((string)($entry[$bodyField] ?? '')), $folder === self::PAGES ? 1 : 2);
    }

    /** The name a field takes among a note's properties: a page's keywords are the `tags` Obsidian and others read. */
    private static function propertyOf(string $folder, string $field): string
    {
        return $folder === self::PAGES && $field === PageBody::KEYWORDS ? self::TAGS : $field;
    }

    /**
     * What a file changes in the Content it stands for: only what differs from the file the wiki would serve, so a value no property can hold stays as it was.
     *
     * @param array<string, mixed> $form
     *
     * @return array{0: array<string, mixed>, 1: array<array-key, mixed>, 2: list<string>} the values to store, the properties no field has, and the files it shows that the wiki lacks
     */
    private function changesIn(string $folder, array $form, string $text, ?ContentFile $file): array
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new BadRequest(_t('WEBDAV_NOT_UTF8'));
        }
        try {
            [$properties, $body] = $this->frontmatter->split($text);
        } catch (ParseException $e) {
            throw new BadRequest(_t('WEBDAV_BROKEN_FRONTMATTER', ['error' => $e->getMessage()]));
        }
        $entry = $file === null ? [] : ['tag' => $file->tag] + $file->body;
        $bodyField = $this->bodyField($folder, $form);
        $fields = $this->fieldsOf($form);
        if (isset($properties[self::TAGS]) && self::propertyOf($folder, PageBody::KEYWORDS) === self::TAGS) {
            $properties = [PageBody::KEYWORDS => array_map(static fn (mixed $tag): mixed => is_string($tag) ? ltrim($tag, '#') : $tag, (array)$properties[self::TAGS])] + array_diff_key($properties, [self::TAGS => 0]);
        }
        $changes = $problems = $awaited = [];
        $missing = $bodyField === null || $file === null ? [] : $this->names->missing($file->tag);
        foreach (array_intersect_key($fields, $properties) as $name => $field) {
            if ($name === $bodyField || !$this->properties->supports($field) || !$field->canEdit($entry)
                || $this->properties->same($properties[$name], $this->properties->toProperty($field, $entry[$name] ?? null))) {
                continue;
            }
            $stored = $this->properties->toStored($field, $properties[$name]);
            $problem = $this->properties->problem($field, $stored);
            $awaitedFile = $this->properties->awaited($field, $stored);
            if ($problem === null && $awaitedFile !== null && $field->isRequired() && $field->isEmpty($entry[$name] ?? null)) {
                $problem = _t('WEBDAV_FILE_NOT_ARRIVED', ['file' => $awaitedFile]);
            }
            if ($problem !== null) {
                $label = trim(html_entity_decode(strip_tags((string)$field->getLabel()), ENT_QUOTES | ENT_HTML5));
                $problems[] = ($label === '' || $label === $name ? $name : "{$label} ({$name})") . " : {$problem}";
                continue;
            }
            if ($awaitedFile !== null) {
                $awaited[] = $awaitedFile;
                continue;
            }
            $changes[$name] = $folder === self::PAGES ? $this->pageValue($field, $stored, $entry) : $stored;
        }
        if ($problems !== []) {
            throw new BadRequest(implode(' ', $problems));
        }
        if ($bodyField === null) {
            if (trim($body) !== '') {
                throw new BadRequest(_t('WEBDAV_FORM_WITHOUT_TEXT'));
            }
        } elseif (($body !== $this->bodyText($folder, $form, $bodyField, $entry) || $missing !== []) && (!isset($fields[$bodyField]) || $fields[$bodyField]->canEdit($entry))) {
            [$linked, $missing] = $this->attached->linksForWiki($body);
            $linked = $this->names->linksForWiki($linked);
            if ($linked !== ($entry[$bodyField] ?? null)) {
                $changes[$bodyField] = $linked;
            }
        }

        return [$changes, array_diff_key($properties, $fields), array_values(array_unique([...$missing, ...$awaited]))];
    }

    /** @param array<string, mixed> $entry */
    private function pageValue(BazarField $field, string $stored, array $entry): mixed
    {
        $name = (string)$field->getPropertyName();
        if ($name === PageBody::KEYWORDS) {
            return $stored === '' ? [] : explode(',', $stored);
        }

        return $field->formatValuesBeforeSave([$name => $stored] + $entry)[$name] ?? '';
    }

    /** @param array<string, mixed> $body */
    private function savePage(string $tag, array $body): void
    {
        if ($this->pages->save($tag, $body) !== 0) {
            throw new Forbidden(_t('BAZ_ERROR_EDIT_UNAUTHORIZED'));
        }
    }

    /**
     * Hands each password over as already stored: as a value, the field would hash it again.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function withoutPasswords(array $form, array $entry): array
    {
        foreach ($this->fieldsOf($form) as $name => $field) {
            if ($field instanceof PasswordField && isset($entry[$name])) {
                $entry["{$name}-previous"] = $entry[$name];
                unset($entry[$name]);
            }
        }

        return Translations::strip($entry);
    }

    /** @param array<string, mixed> $form */
    public function mayCreateIn(array $form): bool
    {
        try {
            $this->refuseNewEntry($form);
        } catch (Forbidden) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $form */
    private function refuseNewEntry(array $form): void
    {
        if (!$this->creation->isOpenTo($form)) {
            throw new Forbidden(_t('ENTRY_CREATION_REFUSED'));
        }
        if ($this->formProperties->createsUser($form)) {
            throw new Forbidden(_t('WEBDAV_FORM_CREATES_ACCOUNTS'));
        }
        $refusal = $this->limit->refusal($form);
        if ($refusal !== null) {
            throw new Forbidden(strip_tags($refusal));
        }
    }

    /** A client that renames or replaces a file deletes it first: the same name brings the same Content back, with its history. */
    private function restoreFromTrash(string $folder, string $tag): ?ContentFile
    {
        $record = $this->trash->record($tag);
        if ($record === null || $record['type'] !== ($folder === self::PAGES ? PageType::PAGE : PageType::ENTRY)
            || !$this->trash->mayHandle($tag) || !$this->trash->restore($tag)) {
            return null;
        }
        $this->names->startNewRequest();
        $file = $this->current($folder, $tag);
        if ($file === null) {
            $this->operations->delete($tag);
        }

        return $file;
    }

    /** Whether the revision on top is this person's own, synced in the last minutes: an editor that saves as one types makes one revision, not fifty. */
    private function continuesTheLastSync(ContentFile $file): bool
    {
        $notes = $this->names->notes($file->tag);

        return $this->isTheirs($file, $notes) && time() - (int)($notes['since'] ?? 0) < self::GROUPED_SECONDS;
    }

    /** @param array<string, mixed> $notes */
    private function isTheirs(ContentFile $file, array $notes): bool
    {
        return ($notes['revision'] ?? null) === $file->revision && ($notes['by'] ?? null) === $this->authentication->getLoggedUserName();
    }

    /** Notes the revision a file made, keeps the file itself when the wiki writes it otherwise, and answers its etag. */
    private function afterSaving(string $folder, string $tag, string $sent, ?ContentFile $before, bool $grouped): ?string
    {
        $file = $this->current($folder, $tag);
        if ($file === null) {
            return null;
        }
        $made = $file->revision !== $before?->revision;
        if ($grouped && $made) {
            $this->db->query("DELETE FROM {$this->db->prefixTable('pages')} WHERE id = ? AND latest = 'N'", [$before?->revision]);
        }
        $this->names->note($tag, [
            'revision' => $file->revision,
            'since' => $grouped ? $this->names->notes($tag)['since'] ?? null : ($made ? time() : null),
            'by' => $this->authentication->getLoggedUserName(),
            'sent' => $this->render($file) === $sent ? null : $sent,
        ]);

        return $file->get() === $sent ? $file->getETag() : null;
    }

    private function refuseWhileHibernated(): void
    {
        if ($this->hibernation->isWikiHibernated()) {
            throw new ServiceUnavailable(_t('WIKI_IN_HIBERNATION'));
        }
    }

    /** Runs a save, a refusal written for the reader becoming the answer the client shows. */
    private function spoken(callable $save): void
    {
        try {
            $save();
        } catch (SpeaksToTheReader|\InvalidArgumentException $refused) {
            throw new BadRequest($refused->getMessage(), 0, $refused);
        }
    }
}
