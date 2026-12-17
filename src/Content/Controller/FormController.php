<?php

namespace YesWiki\Content\Controller;

use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use YesWiki\Admin\Controller\WebhooksController;
use YesWiki\Content\Action\BazarAction;
use YesWiki\Content\Entity\ContentTypeSchema;
use YesWiki\Content\Entity\FieldRole;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\Translations;
use YesWiki\Content\Field\BazarField;
use YesWiki\Content\Field\EnumField;
use YesWiki\Content\Field\FileContentField;
use YesWiki\Content\Field\PasswordField;
use YesWiki\Content\Service\EntryCreation;
use YesWiki\Content\Service\EntryDisplay;
use YesWiki\Content\Service\ExportLinks;
use YesWiki\Content\Service\FieldRoleResolver;
use YesWiki\Content\Service\FormBuilderExtensions;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\FormOverview;
use YesWiki\Content\Service\FormPropertiesService;
use YesWiki\Content\Service\ProposedEntries;
use YesWiki\Content\Service\TranslatableContent;
use YesWiki\Core\YesWikiController;
use YesWiki\Federation\Service\ActivityPubInbox;
use YesWiki\Federation\Service\ActivityPubProfiles;
use YesWiki\Federation\Service\ActivityPubService;
use YesWiki\Federation\Service\WebFingerService;
use YesWiki\Identity\Service\AccountGroups;
use YesWiki\Identity\Service\AclOptions;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Identity\Service\GroupOperationsService;
use YesWiki\Identity\Service\Guard;
use YesWiki\Identity\Service\RequestGuard;
use YesWiki\Kernel\Service\Flash;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\LanguageService;
use YesWiki\Kernel\Service\Redirector;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Entity\Presentation;
use YesWiki\Render\Service\CustomTemplateService;
use YesWiki\Render\Service\LanguageSwitch;
use YesWiki\Render\Service\Performer;
use YesWiki\Render\Service\PresentationCatalog;
use YesWiki\Render\Service\ThemeManager;
use YesWiki\Render\Twig\MarkdownTemplate;

class FormController extends YesWikiController
{
    /** The form-level wording a translator retypes. */
    private const TRANSLATABLE_PROPERTIES = ['label', 'description', 'only_one_entry_message', 'max_entries_message', 'max_entries_count_message'];

    /** What a form's own screen shows of its Content before paging. */
    public const ROWS_PER_PAGE = '50';

    /** The one presentation a form's own screen draws through another template: its admins want the datatable, not the Item table. */
    private const RENDER_AS = ['table' => 'tableau'];
    private const DEFAULT_DISPLAY = 'card';

    /** What the toolbar's sort offers, as the `field` and `order` the entry list takes. */
    public const SORTS = [
        'title:asc' => ['title', 'asc'],
        'title:desc' => ['title', 'desc'],
        'updated_at:desc' => ['updated_at', 'desc'],
        'updated_at:asc' => ['updated_at', 'asc'],
        'created_at:desc' => ['created_at', 'desc'],
        'created_at:asc' => ['created_at', 'asc'],
    ];

    protected CsrfTokenChecker $csrfTokenChecker;
    protected FormManager $formManager;
    protected HibernationService $hibernationService;
    protected ActivityPubService $activityPubService;
    protected WebFingerService $webfingerService;

    public function __construct(FormManager $formManager, HibernationService $hibernationService, CsrfTokenChecker $csrfTokenChecker, ActivityPubService $activityPubService, WebFingerService $webfingerService)
    {
        $this->csrfTokenChecker = $csrfTokenChecker;
        $this->formManager = $formManager;
        $this->hibernationService = $hibernationService;
        $this->activityPubService = $activityPubService;
        $this->webfingerService = $webfingerService;
    }

    /**
     * @param string|null $message
     *
     * @return string
     */
    public function displayAll($message)
    {
        return $this->render('@core/forms/forms_list.twig', [
            'message' => $message,
        ] + $this->getService(FormOverview::class)->all());
    }

    /**
     * A form's own screen, at its tag: what it holds, a way to add to it, and the bazar views over it (ticket 63).
     *
     * @param array<string, mixed> $form
     */
    public function show(array $form): string
    {
        $query = $this->getRequest()->query;
        $view = $query->get(BazarAction::URL_VIEW_PARAM);
        $action = $query->get(BazarAction::URL_ACTION_PARAM);
        $urlFormatter = $this->getService(UrlFormatter::class);

        if ($view === BazarAction::VIEW_FORMS && $action === BazarAction::ACTION_FORM_EDIT) {
            return $this->getService(Redirector::class)->redirect($urlFormatter->href('edit', '', [], false));
        }

        $catalog = $this->getService(PresentationCatalog::class);
        $fitting = $catalog->fitting($form);
        $display = $query->get('display');
        if (!is_string($display) || !in_array($display, array_map(fn (Presentation $p) => $p->name, $fitting), true)) {
            $display = self::DEFAULT_DISPLAY;
        }
        $presentation = $catalog->get($display) ?? new Presentation($display, $display, Presentation::categoryIcon('card'), 'card', [], true);

        $performer = $this->getService(Performer::class);
        $body = $this->isListView($view, $action)
            ? $performer->run('entrylist', 'action', $this->listArguments($form, $presentation))
            : $performer->run('bazar', 'action', ['showmenu' => '0', 'id' => (string)$form['id']]);

        $overview = $this->getService(FormOverview::class)->one($form);
        $message = $query->get('msg');
        $keywords = $query->get('keywords');
        $sort = $query->get('sort');

        return $this->render('@core/forms/form_screen.twig', [
            'form' => $overview,
            'key' => $form['id'],
            'message' => is_string($message) && $message !== '' ? $message : null,
            'isListView' => $this->isListView($view, $action),
            'tag' => (string)($form['tag'] ?? ''),
            'display' => $display,
            'keywords' => is_string($keywords) ? $keywords : '',
            'sort' => is_string($sort) && isset(self::SORTS[$sort]) ? $sort : '',
            'switcher' => $catalog->switcherFor($form),
            'exports' => $this->getService(ExportLinks::class)->forForm($form, [
                'keywords' => is_string($keywords) ? $keywords : '',
                'field' => is_string($sort) ? (self::SORTS[$sort][0] ?? '') : '',
                'order' => is_string($sort) ? (self::SORTS[$sort][1] ?? '') : '',
                'facet' => $this->facetParameter(),
            ]),
            'switchParams' => $this->queryPairsExcept(['display', 'keywords', 'sort', 'pageID', 'wiki', 'view', 'action', 'id', (string)($form['tag'] ?? '')]),
            'listUrl' => $urlFormatter->href('', '', [], false),
            'body' => $body,
        ]);
    }

    /** The bare tag, the search form's own submit, and where the designer sends back after saving all mean "the list". */
    private function isListView(mixed $view, mixed $action): bool
    {
        if ($view === null) {
            return true;
        }
        if ($view === BazarAction::VIEW_FORMS) {
            return $action === null;
        }

        return $view === BazarAction::VIEW_SEARCH && in_array($action, [null, BazarAction::ACTION_SEARCH], true);
    }

    /** The checked facets as the export endpoints spell them: `field=value,value|field=value`. */
    private function facetParameter(): string
    {
        $facets = $this->getRequest()->query->all('facet');
        $parts = [];
        foreach ($facets as $name => $values) {
            $values = array_filter(array_map('strval', is_array($values) ? $values : [$values]), static fn (string $v): bool => $v !== '');
            if ($values !== []) {
                $parts[] = $name . '=' . implode(',', $values);
            }
        }

        return implode('|', $parts);
    }

    /**
     * The current query as name/value pairs, minus the ones a display switch sets itself, so switching keeps the search and the facets.
     *
     * @param list<string> $except
     *
     * @return list<array{name: string, value: string}>
     */
    private function queryPairsExcept(array $except): array
    {
        $pairs = [];
        $queryString = (string)parse_url($this->getRequest()->getRequestUri(), PHP_URL_QUERY);
        foreach (explode('&', $queryString) as $part) {
            if ($part === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $part, 2), 2, '');
            $name = urldecode($name);
            $bare = (string)preg_replace('/\[.*$/', '', $name);
            if (in_array($bare, $except, true) || strcasecmp($bare, $except[count($except) - 1]) === 0) {
                continue;
            }
            $pairs[] = ['name' => $name, 'value' => urldecode($value)];
        }

        return $pairs;
    }

    /**
     * How a form lists what it holds: fifty rows a page, facets above the list for its enum fields, export links that follow the search, cards by default, and a table of its input fields for a built-in type led by the title when no field already names the row -- its rows are pages, accounts or files, and a page's markup is not something to run forty times in a list.
     *
     * @param array<string, mixed> $form
     *
     * @return array<string, mixed>
     */
    private function listArguments(array $form, Presentation $presentation): array
    {
        $arguments = [
            'id' => (string)$form['id'],
            'template' => self::RENDER_AS[$presentation->name] ?? $presentation->name,
            'search' => 'false',
            'shownumentries' => 'false',
            'pagination' => self::ROWS_PER_PAGE,
            'filterposition' => 'top',
            'groupsexpanded' => 'false',
            'resetfiltersbutton' => 'true',
            'showexportbuttons' => 'false',
            'displayfields' => $this->displayFieldsFor($form),
        ];
        $sort = $this->getRequest()->query->get('sort');
        if (is_string($sort) && isset(self::SORTS[$sort])) {
            [$arguments['field'], $arguments['order']] = self::SORTS[$sort];
        }
        $facets = [];
        $columns = [];
        foreach ($form['prepared'] ?? [] as $field) {
            if (!$field instanceof BazarField || $field instanceof PasswordField || $field instanceof FileContentField) {
                continue;
            }
            $name = $field->getPropertyName();
            if (empty($name)) {
                continue;
            }
            if ($field instanceof EnumField) {
                $facets[] = $name;
            }
            if ($name !== PageBody::CONTENT) {
                $columns[] = $name;
            }
        }
        if ($facets !== []) {
            $arguments['groups'] = implode(',', $facets);
        }
        if ($presentation->name !== 'table') {
            return $arguments;
        }
        $arguments += [
            'displayadmincol' => 'yes',
            'displaylastchangedate' => 'yes',
            'displayowner' => 'onlyadmins',
            'displayimagesasthumbnails' => 'true',
        ];
        if (!ContentTypeSchema::isBuiltIn($form[ContentTypeSchema::CONTENT_TYPE] ?? null)) {
            return $arguments;
        }
        if (!in_array(PageBody::TITLE, $columns, true) && ContentTypeSchema::tagMirrorField($form[ContentTypeSchema::CONTENT_TYPE] ?? null) === null) {
            array_unshift($columns, PageBody::TITLE);
        }

        return $arguments + ['columnfieldsids' => implode(',', $columns)];
    }

    /**
     * What a card or a list item shows of an entry, asked of the form's field roles; a page's markup is not a description.
     *
     * @param array<string, mixed> $form
     *
     * @return array<string, string>
     */
    private function displayFieldsFor(array $form): array
    {
        $roles = $this->getService(FieldRoleResolver::class);
        $slots = [
            'visual' => $roles->propertyName($form, FieldRole::IMAGE),
            'description' => $roles->propertyName($form, FieldRole::DESCRIPTION),
            'date' => $roles->propertyName($form, FieldRole::START_DATE),
        ];
        if ($slots['description'] === PageBody::CONTENT) {
            $slots['description'] = null;
        }

        return array_filter($slots, static fn (?string $name): bool => $name !== null && $name !== '');
    }

    /** Pushes the form designer's label keys into the JavaScript catalog. */
    private function loadDesignerTranslations(): void
    {
        $prefixes = ['BAZ_FORM_', 'FORM_BUILDER_', 'FORM_EDIT_', 'BAZ_REACTIONS_', 'BAZAR_VIDEO_'];
        $names = [
            'BAZ_ACTIVATE_COMMENTS', 'BAZ_ACTIVATE_COMMENTS_HINT', 'BAZ_ACTIVATE_REACTIONS',
            'BAZAR_URL_DISPLAY_VIDEO', 'BAZ_BOOKMARKLET_HINT', 'BAZ_FILEFIELD_FILE',
            'GEOLOCATER_GROUP_GEOLOCATIZATION', 'GEOLOCATER_GROUP_GEOLOCATIZATION_HINT',
            'EVERYONE', 'IDENTIFIED_USERS', 'MEMBER_OF_GROUP',
            'NO', 'YES', 'LEFT', 'RIGHT', 'PRIMARY', 'SECONDARY', 'NORMAL_F', 'SMALL_F',
        ];
        $designerKeys = array_filter(
            $GLOBALS['translations'] ?? [],
            function ($key) use ($prefixes, $names) {
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($key, $prefix)) {
                        return true;
                    }
                }

                return in_array($key, $names, true);
            },
            ARRAY_FILTER_USE_KEY,
        );
        $this->getService(LanguageService::class)->loadTranslations($designerKeys, true);
    }

    /**
     * Massages the form-edit POST into the stored entry_* property shapes (ADR-0010): checkbox-gated nested objects become arrays-or-null, empty sub-values are compacted away, the comments toggle becomes a real boolean.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function normalizeFormPropertiesPost(array $data): array
    {
        $data['entry_permit_activate_comments'] = !empty($data['entry_permit_activate_comments']);
        $data['entry_template_grid'] = !empty($data['entry_template_grid']) ? '1' : '0';
        $formWidth = trim((string)($data['entry_form_width'] ?? ''));
        $data['entry_form_width'] = in_array($formWidth, ['narrow', 'wide'], true) ? $formWidth : null;
        unset($data['entry_template'], $data['entry_template_format']);

        $metadatas = array_filter(array_map(function ($value) {
            return trim((string)$value);
        }, (array)($data['entry_metadatas'] ?? [])), function ($value) {
            return $value !== '';
        });
        $data['entry_metadatas'] = $metadatas ?: null;

        $data[FieldRole::FORM_PROPERTY] = FieldRole::normalizeMap($data[FieldRole::FORM_PROPERTY] ?? null);

        if (array_key_exists('max_entries', $data)) {
            $limit = (int)$data['max_entries'];
            $data['max_entries'] = $limit > 0 ? (string)$limit : null;
        }

        if (array_key_exists(AccountGroups::FORM_PROPERTY, $data)) {
            $accountGroups = trim((string)$data[AccountGroups::FORM_PROPERTY]);
            $data[AccountGroups::FORM_PROPERTY] = $accountGroups === '' ? null : $accountGroups;
        }

        if (($data[EntryCreation::PROPOSE_PROPERTY] ?? '') === AclOptions::SUGGESTIONS_CLOSED) {
            $data[EntryCreation::PROPOSE_PROPERTY] = null;
        }

        foreach (['entry_creates_user', 'entry_bookmarklet'] as $property) {
            if (empty($data[$property . '_enable'])) {
                $data[$property] = null;
            } else {
                $config = array_filter(array_map(function ($value) {
                    return trim((string)$value);
                }, (array)($data[$property] ?? [])), function ($value) {
                    return $value !== '';
                });
                $data[$property] = $config ?: null;
            }
            unset($data[$property . '_enable']);
        }

        return $data;
    }

    /**
     * @return string
     */
    public function create()
    {
        if ($this->getService(AclService::class)->isAdmin()) {
            $form = null;
            $post = $this->getRequest()->request;
            if ($post->has('valider')) {
                $form = $this->formManager->getFromRawData($post->all());
                if ($this->formIsValid($form)) {
                    $this->formManager->create($this->normalizeFormPropertiesPost($post->all()));
                    $this->warnAboutNewcomers($post->all());

                    return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_NOUVEAU_FORMULAIRE_ENREGISTRE'], false));
                }
            }

            $this->loadDesignerTranslations();

            return $this->render('@core/forms/forms_form.twig', $this->designerContext($form) + [
                'onlyOneEntryOptionAvailable' => $this->formManager->isAvailableOnlyOneEntryOption(),
            ]);
        }

        return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_AUTH_NEEDED'], false));
    }

    /**
     * @param int|string|null $id from the query string, so possibly absent
     *
     * @return string
     */
    public function update($id)
    {
        if ($id === null) {
            return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'NOT_FOUND'], false));
        }

        if ($this->getService(Guard::class)->isAllowed('saisie_formulaire')) {
            $stored = $this->formManager->getUntranslated($id);
            $translatable = $this->getService(TranslatableContent::class);
            $source = $translatable->sourceLanguageOf($stored ?? []);
            $editing = $translatable->editingLanguage($this->getRequest()->query->get('editlang'), $source);
            $translating = $editing !== $source;

            $form = $stored;
            $webhooks = null;
            $bot = null;
            $post = $this->getRequest()->request;
            if ($post->has('valider')) {
                if ($translating) {
                    $this->formManager->saveTranslations($id, $editing, $translatable->sanitize(
                        $this->postedTranslations($post->all()),
                        $translatable->formPaths($stored ?? [])
                    ));

                    return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_FORMULAIRE_MODIFIE'], false));
                }

                $form = $this->formManager->getFromRawData($post->all());
                $webhooks = $this->postedWebhooks();
                $bot = $webhooks === null ? null : ['name' => trim((string)$post->get('webhook_bot_name', '')), 'icon' => trim((string)$post->get('webhook_bot_icon', ''))];
                if ($this->formIsValid($form) && $this->entryTemplateIsValid((string)$id) && $this->webhooksAreValid((int)$id, $webhooks, $bot['icon'] ?? '')) {
                    $this->formManager->update($this->normalizeFormPropertiesPost($post->all()));
                    $this->warnAboutNewcomers($post->all());
                    $this->saveEntryTemplate((string)$id);
                    if ($webhooks !== null) {
                        $webhooksController = $this->getService(WebhooksController::class);
                        $webhooksController->saveFormWebhooks((int)$id, $webhooks);
                        $webhooksController->saveFormBot((int)$id, $bot['name'], $bot['icon']);
                    }

                    return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_FORMULAIRE_MODIFIE'], false));
                }
            }

            $webhooksContext = [];
            if (!$translating && $this->getService(AclService::class)->isAdmin()) {
                $webhooksController = $this->getService(WebhooksController::class);
                $webhooksContext = [
                    'webhooks' => array_values(array_filter($webhooks ?? $webhooksController->formWebhooks((int)$id), fn (array $row): bool => $row['url'] !== '')),
                    'webhookFormats' => $webhooksController->formats(),
                    'webhookBot' => $bot ?? $webhooksController->formBot((int)$id),
                    'webhookFallbackBot' => $webhooksController->fallbackBot((int)$id),
                ];
            }

            $this->loadDesignerTranslations();
            $this->getService(LanguageSwitch::class)->writing(
                $translatable->editingLanguages($source, $editing, $stored ?? [], $translatable->formPaths($stored ?? []))
            );

            return $this->render('@core/forms/forms_form.twig', $this->designerContext($this->formForEditing($form, $editing, $source)) + [
                'sourceWording' => $translating ? $this->sourceWording($stored ?? []) : [],
                'onlyOneEntryOptionAvailable' => $this->formManager->isAvailableOnlyOneEntryOption() && $this->formManager->isAvailableOnlyOneEntryMessage(),
                'editLanguage' => $editing,
                'editingTranslation' => $translating,
            ] + $webhooksContext);
        }

        return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_NEED_ADMIN_RIGHTS'], false));
    }

    /**
     * Says that a form creating accounts asks for one first.
     *
     * @param array<string, mixed> $posted
     */
    private function warnAboutNewcomers(array $posted): void
    {
        if ($this->getService(EntryCreation::class)->shutsNewcomersOut($this->normalizeFormPropertiesPost($posted))) {
            Flash::warning(_t('FORM_CREATE_ACCESS_SHUTS_NEWCOMERS_OUT'));
        }
    }

    /** @return list<array{format: string, url: string}>|null the webhook rows an admin posted, null when the post carries none */
    private function postedWebhooks(): ?array
    {
        $post = $this->getRequest()->request;
        if (!$post->has('webhooks_posted') || !$this->getService(AclService::class)->isAdmin()) {
            return null;
        }
        $formats = array_values((array)($post->all()['webhook_format'] ?? []));
        $urls = array_values((array)($post->all()['webhook_url'] ?? []));
        $rows = [];
        foreach ($urls as $i => $url) {
            $rows[] = ['format' => (string)($formats[$i] ?? ''), 'url' => trim((string)$url)];
        }

        return $rows;
    }

    /** @param list<array{format: string, url: string}>|null $webhooks flashes the first reason they or the bot avatar cannot be saved */
    private function webhooksAreValid(int $formId, ?array $webhooks, string $botIcon): bool
    {
        $webhooksController = $this->getService(WebhooksController::class);
        $error = $webhooks === null ? null : ($webhooksController->formWebhookError($formId, $webhooks) ?? $webhooksController->formBotError($botIcon));
        if ($error !== null) {
            Flash::error($error);
        }

        return $error === null;
    }

    /**
     * The designer's post, as the paths a form's translations are addressed by.
     *
     * @param array<string, mixed> $posted
     *
     * @return array<string, string>
     */
    private function postedTranslations(array $posted): array
    {
        $values = [];
        foreach (self::TRANSLATABLE_PROPERTIES as $property) {
            if (isset($posted[$property]) && is_scalar($posted[$property])) {
                $values[$property] = (string)$posted[$property];
            }
        }

        $template = json_decode((string)($posted['template'] ?? ''), true);
        foreach (is_array($template) ? $template : [] as $field) {
            $identity = is_array($field) ? TranslatableContent::fieldIdentity($field) : '';
            if ($identity === '') {
                continue;
            }
            foreach ($field as $attribute => $value) {
                if (is_string($attribute) && !in_array($attribute, ['type', 'name', 'handle'], true) && is_scalar($value)) {
                    $values['template.' . $identity . '.' . $attribute] = (string)$value;
                }
            }
        }

        return $values;
    }

    /**
     * What the form says in the language it was written in, keyed the way the designer addresses it: a form property, or `<name or handle>.<attribute>`.
     *
     * @param array<string, mixed> $form
     *
     * @return array<string, string>
     */
    private function sourceWording(array $form): array
    {
        $source = Translations::strip($form);
        $wording = [];
        foreach ($this->getService(TranslatableContent::class)->formPaths($source) as $path) {
            $text = Translations::sourceTextAt($source, $path['path']);
            if ($text !== '') {
                $wording[str_starts_with($path['path'], 'template.') ? substr($path['path'], strlen('template.')) : $path['path']] = $text;
            }
        }

        return $wording;
    }

    /**
     * @param array<string, mixed>|null $form
     *
     * @return array<string, mixed>|null
     */
    private function formForEditing(?array $form, string $language, string $source): ?array
    {
        if ($form === null || $language === $source) {
            return $form;
        }

        $blanked = Translations::strip($form);
        $blanks = [];
        foreach ($this->getService(TranslatableContent::class)->formPaths($blanked) as $path) {
            $blanks[$path['path']] = '';
        }
        $blanked = Translations::applied($blanked, $blanks);

        $blanked = Translations::applied($blanked, Translations::of($form, $language));

        return $this->formManager->getFromRawData($blanked);
    }

    /**
     * @param array<string, mixed> $form
     *
     * @return bool
     */
    private function formIsValid($form)
    {
        $titleTemplate = trim((string)($this->getRequest()->request->get('entry_title_template') ?? $form['entry_title_template'] ?? ''));
        if ($titleTemplate === '') {
            $titleTemplate = FormPropertiesService::DEFAULT_TITLE_TEMPLATE;
        }
        $referenced = $this->getService(FormPropertiesService::class)->referencedFieldNames($titleTemplate);
        $fieldNames = array_filter(array_map(function ($field) {
            return $field->getPropertyName();
        }, $form['prepared']));
        $referencesExistingField = !empty(array_intersect($referenced, $fieldNames));
        if (!$referencesExistingField) {
            Flash::error(_t('BAZ_FORM_NEED_TITLE'));

            return false;
        }
        $invalidNames = $this->formManager->invalidPropertyNames($form);
        if (!empty($invalidNames)) {
            Flash::error(_t('BAZ_FORM_INVALID_FIELD_NAMES', ['names' => htmlspecialchars(implode(', ', $invalidNames))]));

            return false;
        }

        return $this->rolesAreValid($form);
    }

    /**
     * What the designer template needs beyond the form itself, the same for a new form and an edited one.
     *
     * @param array<string, mixed>|null $form
     *
     * @return array<string, mixed>
     */
    private function designerContext(?array $form): array
    {
        $aclOptions = $this->getService(AclOptions::class);
        $contentType = $form[ContentTypeSchema::CONTENT_TYPE] ?? null;

        return [
            'form' => $form,
            'formAndListIds' => $this->getService(EntryDisplay::class)->formAndListNames(),
            'groupsList' => $this->getGroupsListIfEnabled(),
            'lockedFields' => ContentTypeSchema::lockedFieldNames($contentType),
            'entryOnlyPropertiesAvailable' => ContentTypeSchema::acceptsEntryOnlyProperties($contentType),
            'accountPropertiesAvailable' => ContentTypeSchema::acceptsAccountProperties($contentType),
            'fieldRoles' => $this->fieldRolesForDesigner($form),
            'aclOptions' => [
                AclOptions::READ => $aclOptions->for(AclOptions::READ, true),
                AclOptions::WRITE => $aclOptions->for(AclOptions::WRITE, true),
                AclOptions::COMMENT => $aclOptions->for(AclOptions::COMMENT, true),
                AclOptions::SUGGEST => $aclOptions->for(AclOptions::SUGGEST, true),
                AclOptions::CREATE => $aclOptions->for(AclOptions::CREATE, true),
                AclOptions::PROPOSE => $aclOptions->for(AclOptions::PROPOSE, true),
            ],
            'parentFields' => array_map(
                static fn (BazarField $field): string => trim(strip_tags((string)$field->getLabel())) ?: (string)$field->getPropertyName(),
                ProposedEntries::parentFields(empty($form['id']) ? [] : ($this->formManager->getOne($form['id']) ?? []))
            ),
            'shutsNewcomersOut' => $form !== null && $this->getService(EntryCreation::class)->shutsNewcomersOut($form),
            'presentation' => $this->presentationChoices($form),
            'builderExtensions' => $this->getService(FormBuilderExtensions::class)->forDesigner(),
        ] + $this->entryTemplateContext($form);
    }

    /**
     * The themes, squelettes, styles and presets an entry may be shown with, and what this form has picked.
     *
     * @param array<string, mixed>|null $form
     *
     * @return array<string, mixed>
     */
    private function presentationChoices(?array $form): array
    {
        $themeManager = $this->getService(ThemeManager::class);
        $withoutCss = fn (array $files) => array_combine(
            array_keys($files),
            array_map(fn (string $file) => preg_replace('/\.css$/', '', $file), array_keys($files))
        );

        $themes = [];
        foreach ($themeManager->getTemplates() as $name => $theme) {
            $themes[$name] = [
                'squelettes' => $theme['squelette'] ?? [],
                'styles' => $theme['style'] ?? [],
                'presets' => $withoutCss($theme['presets'] ?? []),
            ];
        }
        $customPresets = [];
        foreach (array_keys($themeManager->getCustomCSSPresets()) as $file) {
            $customPresets[ThemeManager::CUSTOM_CSS_PRESETS_PREFIX . $file] = ThemeManager::CUSTOM_CSS_PRESETS_PREFIX . preg_replace('/\.css$/', '', $file);
        }
        $current = is_array($form['entry_metadatas'] ?? null) ? $form['entry_metadatas'] : [];

        return [
            'themes' => $themes,
            'customPresets' => $customPresets,
            'defaults' => [
                'theme' => $themeManager->getFavoriteTheme(),
                'skeleton' => $themeManager->getFavoriteSquelette(),
                'style' => $themeManager->getFavoriteStyle(),
                'css_preset' => $themeManager->getFavoritePreset(),
            ],
            'current' => [
                'theme' => (string)($current['theme'] ?? ''),
                'skeleton' => (string)($current['skeleton'] ?? ''),
                'style' => (string)($current['style'] ?? ''),
                'css_preset' => (string)($current['css_preset'] ?? ''),
            ],
        ];
    }

    /**
     * The entry template editor: an admin's, for a form that already has an id to name the file by.
     *
     * @param array<string, mixed>|null $form
     *
     * @return array<string, mixed>
     */
    private function entryTemplateContext(?array $form): array
    {
        $id = (string)($form['id'] ?? '');
        if ($id === '' || !$this->getService(AclService::class)->isAdmin()) {
            return ['canEditTemplate' => false];
        }
        $service = $this->getService(CustomTemplateService::class);
        $name = $this->entryTemplateName($id);
        $post = $this->getRequest()->request;
        $writable = $service->isWritable();
        $contents = $post->has('entry_template') ? $this->postedEntryTemplate() : $service->read($name);
        $inMarkdown = $writable && (trim($contents) === '' || MarkdownTemplate::isMarked($contents));

        return [
            'canEditTemplate' => true,
            'entryTemplate' => $inMarkdown ? MarkdownTemplate::unmark($contents) : $contents,
            'entryTemplateFile' => $name,
            'entryTemplateWritable' => $writable,
            'entryTemplateInMarkdown' => $inMarkdown,
        ];
    }

    /** The posted entry template as it goes in its file, marked as markdown when the wysiwyg editor wrote it. */
    private function postedEntryTemplate(): string
    {
        $post = $this->getRequest()->request;
        $contents = str_replace(["\r\n", "\r"], "\n", (string)$post->get('entry_template'));

        return $post->get('entry_template_format') === 'markdown' && trim($contents) !== ''
            ? MarkdownTemplate::mark($contents)
            : $contents;
    }

    private function entryTemplateName(string $id): string
    {
        return CustomTemplateService::CORE_NAMESPACE . '/fiche-' . $id . '.twig';
    }

    /** A posted entry template has to compile before anything is saved; a blank one just means "no template". */
    private function entryTemplateIsValid(string $id): bool
    {
        $post = $this->getRequest()->request;
        if (!$post->has('entry_template') || !$this->getService(AclService::class)->isAdmin()) {
            return true;
        }
        $contents = $this->postedEntryTemplate();
        if (trim($contents) === '') {
            return true;
        }

        try {
            $this->getService(CustomTemplateService::class)->check($this->entryTemplateName($id), $contents);
        } catch (\RuntimeException $broken) {
            Flash::error(_t('FORM_EDIT_ENTRY_TEMPLATE_INVALID', ['error' => $broken->getMessage()]));

            return false;
        }

        return true;
    }

    /** Writes `custom/templates/core/fiche-<id>.twig`, or removes it when the editor was emptied. */
    private function saveEntryTemplate(string $id): void
    {
        $post = $this->getRequest()->request;
        if (!$post->has('entry_template') || !$this->getService(AclService::class)->isAdmin()) {
            return;
        }
        $service = $this->getService(CustomTemplateService::class);
        $name = $this->entryTemplateName($id);
        $contents = $this->postedEntryTemplate();

        try {
            if (trim($contents) === '') {
                $service->delete($name);
            } else {
                $service->write($name, $contents);
            }
        } catch (\RuntimeException $failed) {
            Flash::error($failed->getMessage());
        }
    }

    /**
     * The role selects the designer offers: every known role, the field types that can play it, and this form's own mappings.
     *
     * @param array<string, mixed>|null $form
     *
     * @return list<array<string, mixed>>
     */
    private function fieldRolesForDesigner(?array $form): array
    {
        $current = FieldRole::normalizeMap($form[FieldRole::FORM_PROPERTY] ?? null);

        return array_map(fn (string $role) => [
            'name' => $role,
            'property' => FieldRole::FORM_PROPERTY,
            'label' => 'FORM_EDIT_FIELD_ROLE_' . strtoupper($role),
            'types' => FieldRole::compatibleTypes($role),
            'current' => $current[$role] ?? '',
        ], FieldRole::all());
    }

    /**
     * A submitted role map has to name fields the form actually has, of a type that can play the role, and no two roles may name the same field (ticket 11).
     *
     * @param array<string, mixed> $form
     */
    private function rolesAreValid(array $form): bool
    {
        $submitted = $this->getRequest()->request->all()[FieldRole::FORM_PROPERTY] ?? null;
        if (!is_array($submitted)) {
            return true;
        }

        /** @var array<string, BazarField> $byName */
        $byName = [];
        foreach ($form['prepared'] ?? [] as $field) {
            if ($field instanceof BazarField) {
                foreach (array_filter([$field->getName(), $field->getPropertyName()]) as $name) {
                    $byName[$name] = $field;
                }
            }
        }

        $claimed = [];
        foreach ($submitted as $role => $fieldName) {
            $fieldName = is_string($fieldName) ? trim($fieldName) : '';
            if ($fieldName === '' || !FieldRole::isKnown((string)$role)) {
                continue;
            }

            $field = $byName[$fieldName] ?? null;
            if ($field === null) {
                Flash::error(_t('BAZ_FORM_ROLE_UNKNOWN_FIELD', ['role' => $role, 'field' => $fieldName]));

                return false;
            }

            $compatible = FieldRole::compatibleTypes((string)$role);
            if (!empty($compatible) && !in_array($field->getType(), $compatible, true)) {
                Flash::error(_t('BAZ_FORM_ROLE_INCOMPATIBLE_FIELD', [
                    'role' => $role,
                    'field' => $fieldName,
                    'types' => implode(', ', $compatible),
                ]));

                return false;
            }

            $claimKey = $field->getPropertyName() ?: $fieldName;
            if (isset($claimed[$claimKey])) {
                Flash::error(_t('BAZ_FORM_ROLE_FIELD_TWICE', [
                    'field' => $fieldName,
                    'roles' => $claimed[$claimKey] . ', ' . $role,
                ]));

                return false;
            }
            $claimed[$claimKey] = $role;
        }

        return true;
    }

    /**
     * @param int|string|null $id from the query string, so possibly absent
     *
     * @return string
     */
    public function delete($id)
    {
        if ($id === null) {
            return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'NOT_FOUND'], false));
        }

        if ($this->getService(AclService::class)->isAdmin()) {
            try {
                $this->csrfTokenChecker->checkToken('main', 'POST', 'confirmDeleteToken', false);
                $this->formManager->delete($id, true);

                return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_FORMULAIRE_ET_FICHES_SUPPRIMES'], false));
            } catch (TokenNotFoundException $th) {
                return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => $th->getMessage()], false));
            }
        } else {
            return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_NEED_ADMIN_RIGHTS'], false));
        }
    }

    /**
     * @param int|string|null $id from the query string, so possibly absent
     *
     * @return string
     */
    public function empty($id)
    {
        if ($id === null) {
            return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'NOT_FOUND'], false));
        }

        if ($this->getService(AclService::class)->isAdmin()) {
            try {
                $this->csrfTokenChecker->checkToken('main', 'POST', 'confirmEmptyToken', false);
                $this->formManager->clear($id);

                return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_FORMULAIRE_VIDE'], false));
            } catch (TokenNotFoundException $th) {
                return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => $th->getMessage()], false));
            }
        } else {
            return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_NEED_ADMIN_RIGHTS'], false));
        }
    }

    /**
     * @param int|string|null $id from the query string, so possibly absent
     *
     * @return string
     */
    public function clone($id)
    {
        if ($id === null) {
            return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'NOT_FOUND'], false));
        }

        if ($this->getService(Guard::class)->isAllowed('saisie_formulaire')) {
            if (!$this->getService(RequestGuard::class)->linkIsSigned($this->getRequest())) {
                Flash::error(_t('CSRF_TOKEN_FAIL_ERROR'));

                return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire'], false));
            }
            $this->formManager->clone($id);

            return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_FORM_CLONED'], false));
        }

        return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_AUTH_NEEDED'], false));
    }

    /**
     * The ActivityPub screen of a form: its profile, the accounts it follows and the accounts following it.
     *
     * @param int|string|null $id from the query string, so possibly absent
     *
     * @return string
     */
    public function manageAbonnements($id)
    {
        if (!$this->getService(AclService::class)->isAdmin()) {
            return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire', 'msg' => 'BAZ_NEED_ADMIN_RIGHTS'], false));
        }
        $form = $id === null ? null : $this->formManager->getOne($id);
        if ($form === null) {
            return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', ['view' => 'formulaire'], false));
        }

        $post = $this->getRequest()->request;
        if ($post->has('actor_handle') || $post->has('activitypub_username')) {
            $tab = $post->has('activitypub_username') ? 'profile' : 'following';
            if (!$this->refusesActivityPubChanges()) {
                try {
                    $this->csrfTokenChecker->checkToken('main', 'POST', 'csrf-token', false);
                    if ($tab === 'profile') {
                        $this->saveActivityPubProfile($form);
                        Flash::success(_t('BAZ_ACTIVITYPUB_PROFILE_SAVED'));
                    } else {
                        $this->followHandle($form, trim((string)$post->get('actor_handle')));
                        Flash::success(_t('BAZ_FOLLOWING_ADDED'));
                    }
                } catch (\Exception $e) {
                    Flash::error(htmlspecialchars($e->getMessage()));
                }
            }

            $this->redirectToActivityPub($id, $tab);
        }

        $profile = $this->activityPubService->profile($form);
        $followRequests = $this->activityPubService->getFollowRequests($form);
        $tab = $this->getRequest()->query->get('tab');
        if (!in_array($tab, ['profile', 'following', 'followers'], true)) {
            $tab = $profile['username'] === '' ? 'profile' : (empty($followRequests) ? 'following' : 'followers');
        }
        $label = is_string($form['label'] ?? null) ? $form['label'] : '';

        return $this->render('@core/forms/activitypub.twig', [
            'message' => $this->getRequest()->query->get('msg'),
            'form' => $form,
            'tab' => $tab,
            'profile' => $profile,
            'suggestedUsername' => mb_substr(trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower((string)iconv('UTF-8', 'ASCII//TRANSLIT', $label))), '_'), 0, 30),
            'domain' => parse_url($this->getService(UrlFormatter::class)->getBaseUrl(), PHP_URL_HOST),
            'actorUri' => $this->activityPubService->getFormActorUri($form),
            'routes' => $this->activityPubService->routesToCheck($form),
            'isEnabled' => $this->activityPubService->isEnabled($form),
            'followers' => $this->activityPubService->getFollowers($form),
            'followRequests' => $followRequests,
            'following' => $this->activityPubService->getFollowing($form),
            'pendingFollowing' => $this->activityPubService->getPendingFollowing($form),
            'maxFields' => ActivityPubProfiles::MAX_FIELDS,
        ]);
    }

    /**
     * Saves the profile posted from the ActivityPub screen.
     *
     * @param array<string, mixed> $form
     */
    private function saveActivityPubProfile(array $form): void
    {
        $post = $this->getRequest()->request;
        $profile = [
            'username' => $post->get('activitypub_username'),
            'summary' => $post->get('activitypub_summary'),
            'icon' => $post->get('activitypub_icon'),
            'image' => $post->get('activitypub_image'),
            'approve_followers' => $post->has('activitypub_approve_followers'),
            'accept_unfollowed' => $post->has('activitypub_accept_unfollowed'),
            'accept_non_public' => $post->has('activitypub_accept_non_public'),
            'accept_replies' => $post->has('activitypub_accept_replies'),
            'share_imported' => $post->has('activitypub_share_imported'),
            'fields' => [],
        ];
        $values = $post->all('activitypub_field_value');
        foreach ($post->all('activitypub_field_name') as $index => $name) {
            $profile['fields'][(string)$name] = (string)($values[$index] ?? '');
        }
        $this->getService(ActivityPubProfiles::class)->save($form, $profile);
        $saved = $this->getService(FormManager::class)->getOne($form['id']);
        $this->activityPubService->announceProfile(is_array($saved) ? $saved : $form);
    }

    /** @param array<string, mixed> $form */
    private function followHandle(array $form, string $actorHandle): void
    {
        $recipientUri = str_starts_with($actorHandle, 'http') ? $actorHandle : $this->webfingerService->getRemoteActor($actorHandle);
        if (empty($recipientUri)) {
            throw new \Exception(_t('BAZ_ACTIVITYPUB_ACTOR_NOT_FOUND', ['handle' => $actorHandle]));
        }
        $this->activityPubService->follow($form, $recipientUri);
    }

    /** @param int|string|null $id */
    private function redirectToActivityPub($id, string $tab, ?string $message = null): never
    {
        $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', '', array_filter([
            'view' => 'abonnements',
            'action' => 'list',
            'formid' => $id,
            'tab' => $tab,
            'msg' => $message,
        ]), false));
    }

    /** Whether the current user may not change the form's ActivityPub account, with the reason flashed. */
    private function refusesActivityPubChanges(): bool
    {
        if (!$this->getService(AclService::class)->isAdmin()) {
            Flash::error(_t('BAZ_NEED_ADMIN_RIGHTS'));

            return true;
        }
        if ($this->hibernationService->isWikiHibernated()) {
            Flash::error(_t('WIKI_IN_HIBERNATION'));

            return true;
        }

        return false;
    }

    /**
     * Runs an ActivityPub change on a form for an admin, flashing what goes wrong, then goes back to the screen.
     *
     * @param int|string|null                      $id
     * @param callable(array<string, mixed>): void $change
     */
    private function changeActivityPub($id, ?string $actorUri, string $tab, callable $change, ?string $done = null, bool $postedToken = false): never
    {
        if ($this->refusesActivityPubChanges()) {
            $this->redirectToActivityPub($id, $tab);
        }
        $form = $id === null ? null : $this->formManager->getOne($id);
        if ($form === null || empty($actorUri)) {
            $this->redirectToActivityPub($id, $tab, 'NOT_FOUND');
        }
        try {
            if ($postedToken) {
                $this->csrfTokenChecker->checkToken('main', 'POST', 'csrf-token', false);
            } elseif (!$this->getService(RequestGuard::class)->linkIsSigned($this->getRequest())) {
                throw new \Exception(_t('CSRF_TOKEN_FAIL_ERROR'));
            }
            $change($form);
        } catch (\Exception $e) {
            Flash::error(htmlspecialchars($e->getMessage()));

            $this->redirectToActivityPub($id, $tab);
        }

        $this->redirectToActivityPub($id, $tab, $done);
    }

    /**
     * @param int|string|null $id       from the query string, so possibly absent
     * @param string|null     $actorUri
     *
     * @return string
     */
    public function addFollowing($id, $actorUri)
    {
        return $this->changeActivityPub($id, $actorUri, 'following', fn (array $form) => $this->activityPubService->follow($form, (string)$actorUri), 'BAZ_FOLLOWING_ADDED');
    }

    /**
     * @param int|string|null $id       from the query string, so possibly absent
     * @param string|null     $actorUri
     *
     * @return string
     */
    public function removeFollowing($id, $actorUri)
    {
        return $this->changeActivityPub($id, $actorUri, 'following', fn (array $form) => $this->activityPubService->unfollow($form, (string)$actorUri), 'BAZ_FOLLOWING_REMOVED');
    }

    /**
     * @param int|string|null $id       from the query string, so possibly absent
     * @param string|null     $actorUri
     *
     * @return string
     */
    public function syncActorPosts($id, $actorUri)
    {
        return $this->changeActivityPub($id, $actorUri, 'following', function (array $form) use ($actorUri): void {
            $stats = $this->getService(ActivityPubInbox::class)->syncActorPosts((string)$actorUri, $form);
            Flash::success(sprintf(_t('BAZ_SYNC_COMPLETE'), $stats['created'], $stats['updated'], $stats['deleted']));
            if ($stats['failed'] > 0) {
                Flash::warning(sprintf(_t('BAZ_SYNC_FAILED'), $stats['failed']));
            }
        });
    }

    /**
     * Accepts a pending follow request, posted from the followers tab.
     *
     * @param int|string|null $id       from the query string, so possibly absent
     * @param string|null     $actorUri
     *
     * @return string
     */
    public function acceptFollower($id, $actorUri)
    {
        return $this->changeActivityPub($id, $actorUri, 'followers', function (array $form) use ($actorUri): void {
            $this->activityPubService->acceptFollower($form, (string)$actorUri);
            Flash::success(_t('BAZ_ACTIVITYPUB_FOLLOWER_ACCEPTED'));
        }, null, true);
    }

    /**
     * Refuses a pending follow request or removes a follower, telling the remote actor.
     *
     * @param int|string|null $id       from the query string, so possibly absent
     * @param string|null     $actorUri
     *
     * @return string
     */
    public function removeFollower($id, $actorUri)
    {
        return $this->changeActivityPub($id, $actorUri, 'followers', fn (array $form) => $this->activityPubService->rejectFollower($form, (string)$actorUri), 'BAZ_FOLLOWER_REMOVED');
    }

    /**
     * @return string[]|null the names of every group, null when the reader is not an admin
     */
    private function getGroupsListIfEnabled(): ?array
    {
        return $this->getService(AclService::class)->isAdmin()
            ? $this->getService(GroupOperationsService::class)->getAll()
            : null;
    }
}
