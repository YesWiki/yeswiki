<?php

namespace YesWiki\Content\Action;

use Carbon\Carbon;
use YesWiki\Content\Api\ImageApiController;
use YesWiki\Content\Entity\FieldRole;
use YesWiki\Content\Entity\Item;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\SuppliesItems;
use YesWiki\Content\Exception\ParsingMultipleException;
use YesWiki\Content\Field\BazarField;
use YesWiki\Content\Field\CalcField;
use YesWiki\Content\Field\CheckboxField;
use YesWiki\Content\Field\DateField;
use YesWiki\Content\Field\EmailField;
use YesWiki\Content\Field\EnumField;
use YesWiki\Content\Field\ImageField;
use YesWiki\Content\Field\MapField;
use YesWiki\Content\Field\TextareaField;
use YesWiki\Content\Field\TextField;
use YesWiki\Content\Service\BazarListService;
use YesWiki\Content\Service\EntryDateService;
use YesWiki\Content\Service\EntryDisplay;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FieldRoleResolver;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\FormPropertiesService;
use YesWiki\Content\Service\ListIndex;
use YesWiki\Content\Service\TemplateDataFactory;
use YesWiki\Core\YesWikiAction;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Federation\Service\EntryOrigin;
use YesWiki\Files\Service\AttachedFilePaths;
use YesWiki\Files\Service\ImageResizer;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Component\Component;
use YesWiki\Kernel\Component\ProvidesComponents;
use YesWiki\Kernel\Component\Setting;
use YesWiki\Kernel\Component\SettingGroup;
use YesWiki\Kernel\Exception\TemplateNotFound;
use YesWiki\Kernel\Performable\AliasesPerformable;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Service\AssetRegistry;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\LanguageService;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\Paginator;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\SignedTokens;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Kernel\Service\WikiUrls;
use YesWiki\Render\Service\CustomTemplateService;
use YesWiki\Render\Service\PresentationCatalog;
use YesWiki\Render\Service\PresentationRenderer;
use YesWiki\Render\Service\TemplateEngine;
use YesWiki\Search\Service\SearchManager;

class EntryListAction extends YesWikiAction implements AliasesPerformable, RegisteredAction, ProvidesComponents, SuppliesItems
{
    public const TILE_BACKGROUNDS = [
        'OpenStreetMap.Mapnik',
        'OpenStreetMap.DE',
        'OpenStreetMap.France',
        'OpenStreetMap.HOT',
        'OpenTopoMap',
        'Stadia.AlidadeSmooth',
        'Stadia.AlidadeSmoothDark',
        'Stadia.OSMBright',
        'Esri.WorldStreetMap',
        'Esri.WorldTopoMap',
        'Esri.WorldImagery',
        'Esri.WorldTerrain',
        'Esri.WorldShadedRelief',
        'Esri.WorldPhysical',
        'Esri.OceanBasemap',
        'Esri.NatGeoWorldMap',
        'Esri.WorldGrayCanvas',
        'MtbMap',
        'HikeBike.HikeBike',
        'HikeBike.HillShading',
        'BasemapAT.orthofoto',
        'NASAGIBS.ViirsEarthAtNight2012',
    ];

    /** What a `table` with columns means by default: one column per field, labels, the same link as any Presentation. */
    /** The query parameters a list's own controls write. */
    private const LIST_STATE_KEYS = ['facet', 'pageID', 'keywords', 'q', 'sort', 'field', 'order', 'selectedID'];

    private const TABLE_COLUMNS_DEFAULTS = [
        'checkboxfieldsincolumns' => 'false',
        'displayvaluesinsteadofkeys' => 'true',
        'entrydisplay' => 'direct',
    ];

    /** `{{entrylist}}` in page content -- stated, not inferred from the filename. */
    public static function performableName(): string
    {
        return 'entrylist';
    }

    /**
     * The deprecated spellings of `{{entrylist}}` that stored pages still contain (ticket 49).
     *
     * @return array<string, array<string, string>>
     */
    public static function performableAliases(): array
    {
        return [
            'entrymap' => ['template' => 'map'],
            'calendar' => ['template' => 'calendar'],
            'entrytable' => ['template' => 'tableau'],
            'entryuserpage' => ['filteruserasowner' => 'true'],
        ];
    }

    public static function sourceLabel(): string
    {
        return _t('SOURCE_ENTRYLIST');
    }

    /** The form whose entries are listed. */
    public static function formSetting(): Setting
    {
        return Setting::form('id')
            ->label(_t('ACTION_BUILDER_CHOOSE_FORM'))
            ->withIcon('database')
            ->required();
    }

    public static function sourceSettings(): array
    {
        return [
            self::formSetting(),
            Setting::formField('columnfieldsids')
                ->label(_t('PRESENTATION_TABLE_COLUMNS'))
                ->hint(_t('PRESENTATION_TABLE_COLUMNS_HINT'))
                ->default('')
                ->multiple()
                ->extraFields(['form_id', 'created_at', 'updated_at', 'url'])
                ->onlyFor(['presentation-table']),
            Setting::formField('sumfieldsids')
                ->label(_t('AB_bazartableau_sumfieldsids_label'))
                ->hint(_t('AB_bazartableau_sumfieldsids_hint'))
                ->default('')
                ->multiple()
                ->onlyFor(['presentation-table'])
                ->showIf(['columnfieldsids' => 'notNull']),
            Setting::formField('averagefieldsids')
                ->label(_t('AB_bazartableau_averagefieldsids_label'))
                ->hint(_t('AB_bazartableau_sumfieldsids_hint'))
                ->default('')
                ->multiple()
                ->onlyFor(['presentation-table'])
                ->showIf(['columnfieldsids' => 'notNull']),
            Setting::fieldMapping('displayfields')
                ->subSettings(
                    Setting::formField('title')
                        ->label(_t('AB_bazarliste_displayfields_title_label'))
                        ->extraFields(['title'])
                        ->ofTypes(['text'])
                        ->default('title'),
                    Setting::formField('subtitle')
                        ->label(_t('AB_bazarliste_displayfields_subtitle_label'))
                        ->default('')
                        ->extraFields(['owner', 'created_at', 'updated_at']),
                    Setting::formField('visual')
                        ->label(_t('AB_bazarliste_displayfields_visual_label'))
                        ->default('')
                        ->ofTypes(['image'])
                        ->suggests('imagebf_image'),
                    Setting::formField('description')
                        ->label(_t('AB_bazarliste_displayfields_text_label'))
                        ->default(''),
                    Setting::formField('floating')
                        ->label(_t('AB_bazarliste_displayfields_floating_label'))
                        ->default('')
                        ->extraFields(['owner']),
                    Setting::formField('footer')
                        ->label(_t('AB_bazarliste_displayfields_footer_label'))
                        ->default(''),
                    Setting::choice('cta', [
                        '' => _t('AB_bazarliste_cta_none'),
                        'entry' => _t('AB_bazarliste_cta_entry'),
                        'edit' => _t('AB_bazarliste_cta_edit'),
                    ])
                        ->label(_t('AB_bazarliste_cta_label'))
                        ->default(''),
                    Setting::formField('date')
                        ->label(_t('AB_bazarliste_displayfields_date_label'))
                        ->default('')
                        ->ofTypes(['jour', 'listedatedeb', 'listedatefin'])
                        ->extraFields(['created_at', 'updated_at']),
                ),
            Setting::choice('entrydisplay', [
                'direct' => _t('AB_bazarcarto_entrydisplay_option_direct'),
                'accordion' => _t('AB_bazarliste_entrydisplay_option_accordion'),
                'modal' => _t('AB_bazarcarto_entrydisplay_option_modal'),
                'newtab' => _t('AB_bazarcarto_entrydisplay_option_newtab'),
            ])
                ->label(_t('AB_bazarcarto_entrydisplay_label'))
                ->default('direct')
                ->full(),
        ];
    }

    /** @return list<Setting> */
    public static function sourceSelectionSettings(): array
    {
        return self::selectionSettings();
    }

    /** `query`, as conditions rather than as a string. */
    private static function querySetting(): Setting
    {
        return Setting::query('query')
            ->raw('intro', '<h4>' . _t('AB_bazar_query_label') . '</h4>')
            ->hint(_t('AB_bazar_query_hint'))
            ->raw('btn-label-add', _t('AB_bazar_query_add'))
            ->subSettings(
                Setting::formField('name')
                    ->label(_t('AB_bazar_query_field_label'))
                    ->extraFields(['owner', 'created_at', 'updated_at']),
                Setting::choice('operator', [
                    '=' => _t('AB_bazar_query_operator_is'),
                    '!=' => _t('AB_bazar_query_operator_is_not'),
                    '>' => _t('AB_bazar_query_operator_greater'),
                    '>=' => _t('AB_bazar_query_operator_greater_or_equal'),
                    '<' => _t('AB_bazar_query_operator_lower'),
                    '<=' => _t('AB_bazar_query_operator_lower_or_equal'),
                ])
                    ->label(_t('AB_bazar_query_operator_label'))
                    ->default('='),
                Setting::text('values')
                    ->label(_t('AB_bazar_query_values_label'))
                    ->hint(_t('AB_bazar_query_values_hint')),
            );
    }

    /**
     * Which entries, how many, in what order.
     *
     * @return list<Setting>
     */
    private static function selectionSettings(): array
    {
        return [
            Setting::number('pagination')
                ->label(_t('AB_bazar_commons_pagination_label'))
                ->hint(_t('AB_bazar_commons_pagination_hint'))
                ->withIcon('separator-horizontal')
                ->min(0),
            Setting::number('nb')
                ->label(_t('AB_bazar_commons2_nb_label'))
                ->hint(_t('AB_bazar_commons2_nb_hint'))
                ->withIcon('list-numbers')
                ->min(0),
            Setting::formField('field')
                ->label(_t('AB_bazar_sort_field_label'))
                ->default('')
                ->extraFields(['form_id', 'created_at', 'updated_at'])
                ->showIf(['random' => '']),
            Setting::choice('order', [
                'asc' => _t('AB_bazar_commons2_ordre_option_asc'),
                'desc' => _t('AB_bazar_commons2_ordre_option_desc'),
            ])
                ->label(_t('AB_bazar_commons2_ordre_label'))
                ->default('asc')
                ->showIf(['random' => '']),
            Setting::checkbox('random')
                ->title(_t('AB_bazar_order_title'))
                ->label(_t('AB_bazar_random_label'))
                ->withIcon('arrows-shuffle')
                ->checkedValues('1', ''),
            Setting::choice('search', [
                '' => _t('AB_attach_no'),
                'true' => _t('AB_attach_yes'),
            ])
                ->label(_t('AB_bazar_commons_search_label'))
                ->withIcon('search')
                ->default(''),
            self::ownEntriesSetting(),
            self::colorFieldSetting(),
            self::iconFieldSetting(),
            self::querySetting(),
            ...self::facetSettings(),
        ];
    }

    /** Only the entries of whoever reads the page. */
    private static function ownEntriesSetting(): Setting
    {
        return Setting::checkbox('filteruserasowner')
            ->label(_t('AB_bazar_commons2_filter_user_as_owner'))
            ->default('false');
    }

    /** The list field whose value gives an entry its colour. */
    private static function colorFieldSetting(): Setting
    {
        return Setting::formField('colorfield')
            ->label(_t('AB_bazar_commons_colorfield_label'))
            ->extraFields(['form_id'])
            ->raw('only', 'lists');
    }

    /** The list field whose value gives an entry its icon. */
    private static function iconFieldSetting(): Setting
    {
        return Setting::formField('iconfield')
            ->label(_t('AB_bazar_commons_iconfield_label'))
            ->extraFields(['form_id'])
            ->raw('only', 'lists');
    }

    /**
     * The boxes a reader narrows the list with, and how they are laid out.
     *
     * @return list<Setting>
     */
    private static function facetSettings(): array
    {
        return [
            Setting::facets('facets')
                ->raw('intro', '<h4>' . _t('AB_bazar_facettes_intro') . '</h4>')
                ->hint(_t('AB_bazar_facettes_hint'))
                ->raw('btn-label-add', _t('AB_bazar_facettes_btn-label-add'))
                ->subSettings(
                    Setting::formField('field')
                        ->label(_t('AB_bazar_facettes_field_label'))
                        ->extraFields([
                            'form_id',
                        ])
                        ->raw('only', 'lists'),
                    Setting::text('title')
                        ->label(_t('AB_bazar_facettes_title_label')),
                    Setting::icon('icon')
                        ->label('Icone'),
                ),
            Setting::choice('filterposition', [
                'left' => _t('AB_LEFT'),
                'right' => _t('AB_RIGHT'),
                'top' => _t('AB_bazar_commons2_filterposition_top'),
            ])
                ->label(_t('AB_bazar_commons2_filterposition_label'))
                ->showIf('groups'),
            Setting::choice('groupsexpanded', [
                'false' => _t('AB_bazar_commons2_groupsexpanded_false'),
                'true' => _t('AB_bazar_commons2_groupsexpanded_true'),
            ])
                ->label(_t('AB_bazar_commons2_groupsexpanded_label'))
                ->showIf('groups'),
            Setting::range('filtercolsize')
                ->label(_t('AB_bazar_commons2_filtercolsize_label'))
                ->min(1)
                ->max(12)
                ->showIf(['groups' => 'notNull', 'filterposition' => '^(?!top)']),
            Setting::checkbox('filtersresultnb')
                ->label(_t('AB_bazar_commons2_filtersresultnb_label'))
                ->default(true)
                ->showIf('groups'),
            Setting::checkbox('resetfiltersbutton')
                ->label(_t('AB_bazar_commons2_resetfiltersbutton_label'))
                ->default('0')
                ->showIf('groups')
                ->checkedValues('1', '0'),
        ];
    }

    /**
     * The entries, as Items (ticket 37).
     *
     * @return list<Item>
     */
    public function items(): array
    {
        $bazarListService = $this->getService(BazarListService::class);
        $forms = $bazarListService->getForms($this->arguments);
        $entries = $bazarListService->getEntries($this->arguments, $forms);

        return $this->itemsFrom($entries);
    }

    /**
     * @param array<mixed> $entries
     *
     * @return list<Item>
     */
    private function itemsFrom(array $entries): array
    {
        $slots = $this->arguments['displayfields'] ?? [];
        $slots['description'] ??= $slots['text'] ?? null;
        $imageSize = $this->imageSize();
        $datedByStart = in_array(FieldRole::START_DATE, $this->getService(PresentationCatalog::class)->requiredRoles((string)$this->arguments['template']), true);

        $items = [];
        foreach ($entries as $entry) {
            $tag = (string)($entry['tag'] ?? '');
            $dateSlot = $slots['date'] ?? ($datedByStart ? $this->startDateField($entry) : null);
            $badgeName = $slots['floating'] ?? null;
            $badgeDate = $this->isDateSlot($entry, $badgeName) ? self::asDate($entry[$badgeName] ?? null) : null;
            [$image, $imageResize] = $this->image($entry, $slots['visual'] ?? null, ...$imageSize);
            $items[] = new Item(
                id: (string)($entry['id_fiche'] ?? $entry['tag'] ?? ''),
                title: $this->slotText($entry, $slots['title'] ?? null) ?? (string)($entry['title'] ?? $entry['tag'] ?? ''),
                subtitle: $this->slotText($entry, $slots['subtitle'] ?? null),
                description: $this->slotHtml($entry, $slots['description'] ?? null),
                image: $image,
                url: $this->getService(UrlFormatter::class)->href('', $tag),
                date: self::asDate($entry[$dateSlot ?? ''] ?? null),
                badge: $badgeDate === null ? $this->slotText($entry, $badgeName) : null,
                ctaUrl: $this->ctaUrl((string)($slots['cta'] ?? ''), $tag),
                ctaLabel: self::ctaLabel((string)($slots['cta'] ?? '')),
                footer: $this->slotText($entry, $slots['footer'] ?? null),
                badgeDate: $badgeDate,
                imageResize: $imageResize,
                color: $this->itemColor($entry),
                icon: $this->itemIcons($entry),
                entry: $entry,
            );
        }

        return $items;
    }

    /**
     * The entry as its colour and icon read it: when a facet on that field is checked, only the checked values count.
     *
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function shownValues(array $entry, string $field): array
    {
        $checked = $this->getService(BazarListService::class)->checkedFacets()[$field] ?? [];
        if ($checked === [] || !isset($entry[$field])) {
            return $entry;
        }
        $values = is_array($entry[$field]) ? $entry[$field] : explode(',', (string)$entry[$field]);
        $entry[$field] = implode(',', array_values(array_intersect(array_map('strval', $values), $checked)));

        return $entry;
    }

    /** @param array<string, mixed> $entry */
    private function startDateField(array $entry): ?string
    {
        $form = $this->getService(FormManager::class)->getOne((string)($entry['form_id'] ?? $entry['id_typeannonce'] ?? ''));

        return $this->getService(FieldRoleResolver::class)->propertyName($form, FieldRole::START_DATE);
    }

    /** @param array<string, mixed> $entry */
    private function itemColor(array $entry): ?string
    {
        $field = (string)($this->arguments['colorfield'] ?? '');
        $color = $this->getService(EntryDisplay::class)->markerColorFor(
            $this->arguments['color'] ?? null,
            $field,
            $field === '' ? $entry : $this->shownValues($entry, $field)
        );

        return $color === '' ? null : $color;
    }

    /**
     * The icon of every value the entry holds in its icon field.
     *
     * @param array<string, mixed> $entry
     */
    private function itemIcons(array $entry): ?string
    {
        $field = (string)($this->arguments['iconfield'] ?? '');
        if ($field === '') {
            return null;
        }
        $icons = $this->getService(EntryDisplay::class)->iconsForEntry($field, $this->shownValues($entry, $field));

        return $icons === [] ? null : implode(' ', $icons);
    }

    /** @param array<string, mixed> $entry */
    private function itemIcon(array $entry): ?string
    {
        $field = (string)($this->arguments['iconfield'] ?? '');
        if ($field === '') {
            return null;
        }
        $icon = $this->getService(EntryDisplay::class)->iconForEntry($field, $this->shownValues($entry, $field), '');

        return is_string($icon) && $icon !== '' ? $icon : null;
    }

    /** @param array<string, mixed> $entry */
    private function fieldOf(array $entry, ?string $name): ?BazarField
    {
        if (empty($name) || (!isset($entry['id_typeannonce']) && !isset($entry['form_id']))) {
            return null;
        }

        return $this->getService(FormManager::class)
            ->findFieldFromNameOrPropertyName($name, (string)($entry['form_id'] ?? $entry['id_typeannonce']));
    }

    /** @param array<string, mixed> $entry */
    private function isDateSlot(array $entry, ?string $name): bool
    {
        return in_array($name, ['created_at', 'updated_at'], true) || $this->fieldOf($entry, $name) instanceof DateField;
    }

    /** @param array<string, mixed> $entry */
    /**
     * A slot the presentation prints as HTML: a textarea in its own syntax, anything else as escaped text.
     *
     * @param array<string, mixed> $entry
     */
    private function slotHtml(array $entry, ?string $name): ?string
    {
        if (empty($name) || !isset($entry[$name])) {
            return null;
        }
        $field = $this->fieldOf($entry, $name);
        if ($field instanceof TextareaField) {
            $html = $field->formattedValue($entry);

            return $html === '' ? null : $html;
        }
        $text = $this->slotText($entry, $name);

        return $text === null ? null : nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8', false));
    }

    /** @param array<string, mixed> $entry */
    private function slotText(array $entry, ?string $name): ?string
    {
        if (empty($name) || !isset($entry[$name])) {
            return null;
        }
        $value = $entry[$name];
        $field = $this->fieldOf($entry, $name);

        if ($field instanceof EmailField) {
            return null;
        }
        if ($field instanceof EnumField) {
            $options = $field->getOptions();
            $keys = is_array($value) ? $value : explode(',', (string)$value);
            $labels = array_map(
                static fn ($key) => is_scalar($options[trim((string)$key)] ?? null) ? (string)$options[trim((string)$key)] : trim((string)$key),
                array_filter($keys, static fn ($key) => is_scalar($key) && trim((string)$key) !== '')
            );
            $value = implode(', ', $labels);
        } elseif ($this->isDateSlot($entry, $name)) {
            $value = $this->humanDate($value);
        }

        return is_scalar($value) && (string)$value !== '' ? (string)$value : null;
    }

    /** A stored date as a reader of this page writes it, with the time when it has one. */
    private function humanDate(mixed $stored): ?string
    {
        if (!is_string($stored) || trim($stored) === '') {
            return null;
        }
        try {
            $moment = Carbon::parse($stored);
        } catch (\Throwable) {
            return null;
        }
        $moment->locale($this->getService(LanguageService::class)->preferredLanguage());
        $hasTime = preg_match('/[T ]\d{2}:\d{2}/', $stored) === 1;

        return $moment->isoFormat($hasTime ? 'LL LT' : 'LL');
    }

    /** @return array{int, int, string} the width, height and mode a card's picture is cut to */
    private function imageSize(): array
    {
        if (str_starts_with((string)($this->arguments['template'] ?? ''), 'print-')) {
            return [1600, 1600, 'fit'];
        }
        $columns = max(1, (int)($this->arguments['columns'] ?? 0) ?: 3);
        $width = (int)ceil(1170 / $columns) * 2;
        $style = (string)($this->arguments['style'] ?? '');
        $height = $style === 'square' ? $width : intdiv($width * 2, 3);
        $fit = (string)($this->arguments['imgstyle'] ?? $this->arguments['imagefit'] ?? '') === 'contain' ? 'fit' : 'crop';

        return [$width, $height, $fit];
    }

    /**
     * An entry's picture as an `<img>` can point at it, with what the page needs to ask for its thumbnail when none is cached yet.
     *
     * @param array<string, mixed> $entry
     *
     * @return array{0: ?string, 1: ?array{filename: string, width: int, height: int, mode: string, token: string}}
     */
    private function image(array $entry, ?string $name, int $width, int $height, string $mode): array
    {
        $value = empty($name) ? null : ($entry[$name] ?? null);
        if (!is_string($value) || $value === '') {
            return [null, null];
        }
        if (preg_match('#^(https?:)?//#i', $value) === 1) {
            return [
                preg_match('#api/files/[^/?&]+/download#', $value) === 1 && $mode === 'crop'
                    ? $value . (str_contains($value, '?') ? '&' : '?') . 'mode=crop'
                    : $value,
                null,
            ];
        }

        $storage = $this->getService(Storage::class);
        $resizer = $this->getService(ImageResizer::class);
        $uploads = rtrim($this->getService(AttachedFilePaths::class)->uploadPath(), '/');
        foreach (["$uploads/$value", $uploads . '/' . ($entry['tag'] ?? '') . "/$value"] as $path) {
            if (!$storage->exists($path)) {
                continue;
            }
            $thumbnail = $resizer->resizedFilename($path, (string)$width, (string)$height, $mode);
            if ($storage->exists($thumbnail)) {
                return [$storage->url($thumbnail), null];
            }
            $relative = substr($path, strlen($uploads) + 1);
            if (str_contains($relative, '/') || $this->isExported()) {
                $resized = $resizer->cached($path, (string)$width, (string)$height, $mode);

                return [$storage->url($resized !== '' ? $resized : $path), null];
            }
            $tokenId = str_replace(['{width}', '{height}', '{mode}'], [(string)$width, (string)$height, $mode], ImageApiController::POST_CACHE_URLIMAGE_TOKEN_ID);

            return [$storage->url($path), [
                'filename' => $relative,
                'width' => $width,
                'height' => $height,
                'mode' => $mode,
                'token' => $this->getService(SignedTokens::class)->sign($tokenId),
            ]];
        }

        return [null, null];
    }

    /** Where an item's button goes, if the list asked for one. */
    private function ctaUrl(string $mode, string $tag): ?string
    {
        if ($tag === '' || !in_array($mode, ['entry', 'edit'], true)) {
            return null;
        }

        return $this->getService(UrlFormatter::class)->href($mode === 'edit' ? 'edit' : '', $tag);
    }

    private static function ctaLabel(string $mode): ?string
    {
        return match ($mode) {
            'entry' => _t('AB_bazarliste_cta_entry'),
            'edit' => _t('AB_bazarliste_cta_edit'),
            default => null,
        };
    }

    /** An entry's stored date, as the ISO-8601 string an Item carries, or nothing at all. */
    private static function asDate(mixed $stored): ?string
    {
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        $timestamp = strtotime($stored);

        return $timestamp === false ? null : date('c', $timestamp);
    }

    public function components(): array
    {
        return [
            ...$this->customTemplateComponents(),

            Component::for('entrylist-any')
                ->writes('entrylist')
                ->category(Category::Lists)
                ->family('list')
                ->label(_t('AB_bazarliste_label'))
                ->icon('layout-list')
                ->previewHeight('450px')
                ->notOffered()
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings()),
            Component::for('entrylist')
                ->category(Category::Lists)
                ->family('list')
                ->label(_t('AB_bazarliste_label'))
                ->icon('layout-list')
                ->pin('template', 'liste_accordeon')
                ->description(_t('AB_bazarliste_description'))
                ->previewHeight('450px')
                ->notOffered()
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings())
                ->settings(
                    Setting::fieldMapping('displayfields')
                        ->subSettings(
                            Setting::formField('title')
                            ->label(_t('AB_bazarliste_displayfields_title_label'))
                            ->default('bf_titre'),
                            Setting::formField('subtitle')
                            ->label(_t('AB_bazarliste_displayfields_subtitle_label'))
                            ->default('')
                            ->extraFields([
                                'owner',
                                'created_at',
                                'updated_at',
                            ]),
                            Setting::formField('floating')
                            ->label(_t('AB_bazarliste_displayfields_floating_label'))
                            ->default('')
                            ->extraFields([
                                'owner',
                                'created_at',
                                'updated_at',
                            ]),
                            Setting::formField('visual')
                            ->label(_t('AB_bazarliste_displayfields_visual_label'))
                            ->default('')
                            ->extraFields([
                                'owner',
                                'created_at',
                                'updated_at',
                            ]),
                        ),
                ),
            Component::for('entrymap')
                ->writes('entrylist')
                ->category(Category::Lists)
                ->family('map')
                ->label(_t('AB_bazarcarto_label'))
                ->icon('map-2')
                ->pin('template', 'map')
                ->description(_t('AB_bazarcarto_description'))
                ->hint(_t('AB_bazarcarto_hint'))
                ->previewHeight('450px')
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings())
                ->settings(
                    Setting::choice('provider', self::TILE_BACKGROUNDS)
                        ->label(_t('AB_bazarcarto_provider_label'))
                        ->default('OpenStreetMap.Mapnik')
                        ->required(),
                    Setting::geo('coordinates')
                        ->label(_t('AB_bazarcarto_coordinates_label')),
                    Setting::checkbox('cluster')
                        ->label(_t('AB_bazarcarto_cluster_label'))
                        ->default('false'),
                    Setting::text('width')
                        ->label(_t('AB_bazarcarto_width_label'))
                        ->hint('500px, 100%...')
                        ->default('100%'),
                    Setting::text('height')
                        ->label(_t('AB_bazarcarto_height_label'))
                        ->default('700px'),
                    Setting::choice('entrydisplay', [
                        'direct' => _t('AB_bazarcarto_entrydisplay_option_direct'),
                        'sidebar' => _t('AB_bazarcarto_entrydisplay_option_sidebar'),
                        'modal' => _t('AB_bazarcarto_entrydisplay_option_modal'),
                        'newtab' => _t('AB_bazarcarto_entrydisplay_option_newtab'),
                        'popup' => _t('AB_bazarcarto_entrydisplay_option_popup'),
                    ])
                        ->label(_t('AB_bazarcarto_entrydisplay_label'))
                        ->default('sidebar'),
                    Setting::choice('popuptemplate', [
                        '_map_popup_html.twig' => _t('AB_bazarcarto_popuptemplate_entry_from_html'),
                        '_map_popup_from_data.twig' => _t('AB_bazarcarto_popuptemplate_entry_from_data'),
                        'custom' => _t('AB_bazarcarto_popuptemplate_custom'),
                    ])
                        ->label(_t('AB_bazarcarto_popuptemplate_label'))
                        ->suggests('_map_popup_html.twig')
                        ->showIf([
                            'entrydisplay' => 'popup',
                        ]),
                    Setting::text('popupcustomtemplate')
                        ->label(_t('AB_bazarcarto_popupcustomtemplate_label'))
                        ->hint(_t('AB_bazarcarto_popupcustomtemplate_hint'))
                        ->suggests('custom_map_popup.twig')
                        ->showIf([
                            'entrydisplay' => 'popup',
                            'popuptemplate' => 'custom',
                        ]),
                    Setting::formField('popupselectedfields')
                        ->label(_t('AB_bazarliste_popupselectedfields_label'))
                        ->default('')
                        ->multiple()
                        ->showIf([
                            'entrydisplay' => 'popup',
                            'popuptemplate' => '_map_popup_html.twig|custom',
                        ]),
                    Setting::formField('necessary_fields')
                        ->label(_t('AB_bazarliste_popupneededfields_label'))
                        ->suggests('bf_titre,imagebf_image')
                        ->multiple()
                        ->showIf([
                            'entrydisplay' => 'popup',
                            'popuptemplate' => '_map_popup_from_data.twig|custom',
                        ]),
                    Setting::fieldMapping('displayfields')
                        ->subSettings(
                            Setting::formField('markerhover')
                            ->label(_t('AB_bazarcarto_displayfields_markhover_label'))
                            ->default('bf_titre'),
                        ),
                    Setting::checkbox('smallmarker')
                        ->label(_t('AB_bazarcarto_smallmarker_label'))
                        ->default('0')
                        ->checkedValues('1', '0'),
                    Setting::checkbox('scrollwheelzoom')
                        ->label(_t('AB_bazarcarto_zoommolette_label'))
                        ->default('false'),
                ),
            Component::for('bazarcalendar')
                ->writes('entrylist')
                ->category(Category::Lists)
                ->family('calendar')
                ->label(_t('AB_bazarcalendar'))
                ->icon('calendar')
                ->pin('template', 'calendar')
                ->description(_t('AB_bazarcalendar_description'))
                ->previewHeight('450px')
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings())
                ->settings(
                    Setting::fieldMapping('fieldmapping')
                        ->subSettings(
                            Setting::formField('bf_date_debut_evenement')
                            ->label(_t('AB_bazar_bf_date_debut_evenement_label'))
                            ->default(''),
                            Setting::formField('bf_date_fin_evenement')
                            ->label(_t('AB_bazar_bf_date_fin_evenement_label'))
                            ->default(''),
                        ),
                    Setting::choice('showlist', [
                        'week' => _t('AB_bazarcalendar_showlist_week'),
                        'month' => _t('AB_bazarcalendar_showlist_month'),
                        'year' => _t('AB_bazarcalendar_showlist_year'),
                    ])
                        ->label(_t('AB_bazarcalendar_showlist_label'))
                        ->default('year'),
                    Setting::choice('initialview', [
                        'dayGridMonth' => _t('AB_bazarcalendar_initialview_month'),
                        'timeGridWeek' => _t('AB_bazarcalendar_initialview_week'),
                        'timeGridDay' => _t('AB_bazarcalendar_initialview_day'),
                        'list' => _t('AB_bazarcalendar_initialview_list'),
                    ])
                        ->label(_t('AB_bazarcalendar_initialview_label'))
                        ->default('dayGridMonth'),
                    Setting::choice('entrydisplay', [
                        'direct' => _t('AB_bazarcarto_entrydisplay_option_direct'),
                        'sidebar' => _t('AB_bazarcarto_entrydisplay_option_sidebar'),
                        'modal' => _t('AB_bazarcarto_entrydisplay_option_modal'),
                        'newtab' => _t('AB_bazarcarto_entrydisplay_option_newtab'),
                    ])
                        ->label(_t('AB_bazarcarto_entrydisplay_label'))
                        ->default('modal')
                        ->suggests('modal'),
                    Setting::checkbox('showicalbutton')
                        ->label(_t('AB_bazarcarto_showicalbutton_label'))
                        ->default('false'),
                ),
            Component::for('bazaragenda')
                ->writes('entrylist')
                ->category(Category::Lists)
                ->family('calendar')
                ->label(_t('AB_bazaragenda_label'))
                ->icon('calendar-event')
                ->pin('template', 'agenda')
                ->description(_t('AB_bazaragenda_description'))
                ->previewHeight('450px')
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings())
                ->settings(
                    Setting::fieldMapping('fieldmapping')
                        ->subSettings(
                            Setting::formField('bf_date_debut_evenement')
                            ->label(_t('AB_bazar_bf_date_debut_evenement_label'))
                            ->default('')
                            ->extraFields([
                                'created_at',
                                'updated_at',
                            ]),
                            Setting::formField('bf_date_fin_evenement')
                            ->label(_t('AB_bazar_bf_date_fin_evenement_label'))
                            ->default('')
                            ->extraFields([
                                'created_at',
                                'updated_at',
                            ]),
                        ),
                    Setting::number('columns')
                        ->label(_t('AB_bazaragenda_nbcol_label'))
                        ->default(''),
                    Setting::checkbox('modal')
                        ->label(_t('AB_bazaragenda_modal_label'))
                        ->default('')
                        ->checkedValues('1', ''),
                ),
            Component::for('bazarannuaire')
                ->writes('entrylist')
                ->category(Category::Lists)
                ->family('card')
                ->label(_t('AB_bazarannuaire_label'))
                ->icon('list-details')
                ->pin('template', 'annuaire_alphabetique')
                ->description(_t('AB_bazarannuaire_description'))
                ->previewHeight('450px')
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings()),
            Component::for('bazarcarousel')
                ->writes('entrylist')
                ->category(Category::Lists)
                ->family('card')
                ->label(_t('AB_bazarcarousel_label'))
                ->icon('arrows-horizontal')
                ->pin('template', 'carousel')
                ->description(_t('AB_bazarcarousel_description'))
                ->hint(_t('AB_bazarcarousel_hint'))
                ->previewHeight('450px')
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings())
                ->settings(
                    Setting::checkbox('notitle')
                        ->label(_t('AB_bazarcarousel_sanstitre_label'))
                        ->default('')
                        ->checkedValues('oui', ''),
                    Setting::checkbox('withpage')
                        ->label(_t('AB_bazarcarousel_avecpage_label'))
                        ->hint(_t('AB_bazarcarousel_avecpage_hint'))
                        ->default('')
                        ->checkedValues('oui', ''),
                    Setting::checkbox('showlinkinsteadofurl')
                        ->label(_t('AB_bazarcarousel_showlinkinsteadofurl_label'))
                        ->default('')
                        ->checkedValues('oui', ''),
                    Setting::fieldMapping('fieldmapping')
                        ->subSettings(
                            Setting::formField('bf_titre')
                            ->label(_t('AB_bazarcarousel_bf_titre_label'))
                            ->default('')
                            ->extraFields([
                                'owner',
                            ]),
                        ),
                ),
            Component::for('bazarlistephotobox')
                ->writes('entrylist')
                ->category(Category::Lists)
                ->family('card')
                ->label(_t('AB_bazarlistephotobox_label'))
                ->icon('photo')
                ->pin('template', 'photobox')
                ->description(_t('AB_bazarlistephotobox_description'))
                ->hint(_t('AB_bazarlistephotobox_hint'))
                ->previewHeight('450px')
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings()),
            Component::for('bazarlisteliens')
                ->writes('entrylist')
                ->category(Category::Lists)
                ->family('list')
                ->label(_t('AB_bazarlisteliens_label'))
                ->icon('link')
                ->pin('template', 'liste_liens')
                ->description(_t('AB_bazarlisteliens_description'))
                ->previewHeight('450px')
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings()),
            Component::for('bazarblog')
                ->writes('entrylist')
                ->category(Category::Lists)
                ->family('list')
                ->label(_t('AB_bazarblog_label'))
                ->icon('file')
                ->pin('template', 'blog')
                ->description(_t('AB_bazarblog_description'))
                ->hint(_t('AB_bazarblog_hint'))
                ->previewHeight('450px')
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings())
                ->settings(
                    Setting::checkbox('header')
                        ->label(_t('AB_bazarblog_header_label'))
                        ->default('true')
                        ->checkedValues('true', 'false'),
                    Setting::checkbox('show_author')
                        ->label(_t('AB_bazarblog_show_author_label'))
                        ->default('1')
                        ->checkedValues('1', '0'),
                    Setting::checkbox('show_date')
                        ->label(_t('AB_bazarblog_show_date_label'))
                        ->default('1')
                        ->checkedValues('1', '0'),
                    Setting::fieldMapping('fieldmapping')
                        ->subSettings(
                            Setting::formField('created_at')
                            ->label(_t('AB_bazarblog_date_creation_fiche_label'))
                            ->default('')
                            ->extraFields([
                                'created_at',
                                'updated_at',
                            ]),
                        ),
                ),
            Component::for('bazartableau')
                ->writes('entrylist')
                ->category(Category::Lists)
                ->family('table')
                ->label(_t('AB_bazartableau_label'))
                ->icon('table')
                ->pin('template', 'tableau.tpl.html')
                ->description(_t('AB_bazartableau_description'))
                ->previewHeight('450px')
                ->notOffered()
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings())
                ->settings(
                    Setting::formField('columnfieldsids')
                        ->label(_t('AB_bazartableau_columnfieldsids_label'))
                        ->hint(_t('AB_bazartableau_columnfieldsids_hint'))
                        ->default('')
                        ->multiple()
                        ->extraFields([
                            'form_id',
                            'created_at',
                            'updated_at',
                            'url',
                        ]),
                    Setting::text('columntitles')
                        ->label(_t('AB_bazartableau_columntitles_label'))
                        ->hint(_t('AB_bazartableau_columntitles_hint'))
                        ->default(''),
                    Setting::checkbox('checkboxfieldsincolumns')
                        ->label(_t('AB_bazartableau_checkboxfieldsincolumns_label'))
                        ->default('true')
                        ->checkedValues('true', 'false'),
                    Setting::checkbox('displayimagesasthumbnails')
                        ->label(_t('AB_bazartableau_displayimagesasthumbnails_label'))
                        ->default('false')
                        ->checkedValues('true', 'false'),
                    Setting::checkbox('displayvaluesinsteadofkeys')
                        ->label(_t('AB_bazartableau_displayvaluesinsteadofkeys_label'))
                        ->default('false')
                        ->checkedValues('true', 'false'),
                    Setting::formField('sumfieldsids')
                        ->label(_t('AB_bazartableau_sumfieldsids_label'))
                        ->hint(_t('AB_bazartableau_sumfieldsids_hint'))
                        ->default('')
                        ->multiple(),
                    Setting::formField('averagefieldsids')
                        ->label(_t('AB_bazartableau_averagefieldsids_label'))
                        ->hint(_t('AB_bazartableau_sumfieldsids_hint'))
                        ->default('')
                        ->multiple(),
                    Setting::choice('displayadmincol', [
                        '' => _t('NO'),
                        'yes' => _t('YES'),
                        'onlyadmins' => _t('AB_bazartableau_displayadmincol_onlyadmins'),
                    ])
                        ->label(_t('AB_bazartableau_displayadmincol_label'))
                        ->hint(_t('AB_bazartableau_displayadmincol_hint'))
                        ->default(''),
                    Setting::choice('displaycreationdate', [
                        '' => _t('NO'),
                        'yes' => _t('YES'),
                        'onlyadmins' => _t('AB_bazartableau_displayadmincol_onlyadmins'),
                    ])
                        ->label(_t('AB_bazartableau_displaycreationdate_label'))
                        ->default(''),
                    Setting::choice('displaylastchangedate', [
                        '' => _t('NO'),
                        'yes' => _t('YES'),
                        'onlyadmins' => _t('AB_bazartableau_displayadmincol_onlyadmins'),
                    ])
                        ->label(_t('AB_bazartableau_displaylastchangedate_label'))
                        ->default(''),
                    Setting::choice('displayowner', [
                        '' => _t('NO'),
                        'yes' => _t('YES'),
                        'onlyadmins' => _t('AB_bazartableau_displayadmincol_onlyadmins'),
                    ])
                        ->label(_t('AB_bazartableau_displayowner_label'))
                        ->default(''),
                    Setting::text('defaultcolumnwidth')
                        ->label(_t('AB_bazartableau_defaultcolumnwidth_label'))
                        ->hint(_t('AB_bazartableau_defaultcolumnwidth_hint'))
                        ->default(''),
                    Setting::columnsWidth('columnswidth')
                        ->label(_t('AB_bazartableau_columnswidth_label'))
                        ->hint(_t('AB_bazartableau_columnswidth_hint'))
                        ->subSettings(
                            Setting::formField('field')
                            ->label(_t('AB_bazartableau_columnswidth_field_label')),
                            Setting::text('width')
                            ->label(_t('AB_bazartableau_columnswidth_width_label'))
                            ->default(''),
                        ),
                    Setting::checkbox('exportallcolumns')
                        ->label(_t('AB_bazartableau_exportallcolumns_label'))
                        ->default('false'),
                ),
            Component::for('bazarmapandtable')
                ->writes('entrylist')
                ->category(Category::Lists)
                ->family('map')
                ->label(_t('AB_BAZAR_MAP_AND_TABLE_LABEL'))
                ->icon('map-2')
                ->pin('template', 'map-and-table')
                ->description(_t('AB_bazarcarto_description'))
                ->hint(_t('AB_bazarcarto_hint'))
                ->previewHeight('450px')
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings())
                ->settings(
                    Setting::choice('provider', self::TILE_BACKGROUNDS)
                        ->label(_t('AB_bazarcarto_provider_label'))
                        ->default('OpenStreetMap.Mapnik')
                        ->required(),
                    Setting::geo('coordinates')
                        ->label(_t('AB_bazarcarto_coordinates_label')),
                    Setting::checkbox('cluster')
                        ->label(_t('AB_bazarcarto_cluster_label'))
                        ->default('false'),
                    Setting::text('width')
                        ->label(_t('AB_bazarcarto_width_label'))
                        ->hint('500px, 100%...')
                        ->default('100%'),
                    Setting::text('height')
                        ->label(_t('AB_bazarcarto_height_label'))
                        ->default('300px'),
                    Setting::choice('entrydisplay', [
                        'direct' => _t('AB_bazarcarto_entrydisplay_option_direct'),
                        'sidebar' => _t('AB_bazarcarto_entrydisplay_option_sidebar'),
                        'modal' => _t('AB_bazarcarto_entrydisplay_option_modal'),
                        'newtab' => _t('AB_bazarcarto_entrydisplay_option_newtab'),
                        'popup' => _t('AB_bazarcarto_entrydisplay_option_popup'),
                    ])
                        ->label(_t('AB_bazarcarto_entrydisplay_label'))
                        ->default('sidebar'),
                    Setting::choice('popuptemplate', [
                        '_map_popup_html.twig' => _t('AB_bazarcarto_popuptemplate_entry_from_html'),
                        '_map_popup_from_data.twig' => _t('AB_bazarcarto_popuptemplate_entry_from_data'),
                        'custom' => _t('AB_bazarcarto_popuptemplate_custom'),
                    ])
                        ->label(_t('AB_bazarcarto_popuptemplate_label'))
                        ->suggests('_map_popup_html.twig')
                        ->showIf([
                            'entrydisplay' => 'popup',
                        ]),
                    Setting::text('popupcustomtemplate')
                        ->label(_t('AB_bazarcarto_popupcustomtemplate_label'))
                        ->hint(_t('AB_bazarcarto_popupcustomtemplate_hint'))
                        ->suggests('custom_map_popup.twig')
                        ->showIf([
                            'entrydisplay' => 'popup',
                            'popuptemplate' => 'custom',
                        ]),
                    Setting::formField('popupselectedfields')
                        ->label(_t('AB_bazarliste_popupselectedfields_label'))
                        ->default('')
                        ->multiple()
                        ->showIf([
                            'entrydisplay' => 'popup',
                            'popuptemplate' => '_map_popup_html.twig|custom',
                        ]),
                    Setting::formField('necessary_fields')
                        ->label(_t('AB_bazarliste_popupneededfields_label'))
                        ->suggests('bf_titre,imagebf_image')
                        ->multiple()
                        ->showIf([
                            'entrydisplay' => 'popup',
                            'popuptemplate' => '_map_popup_from_data.twig|custom',
                        ]),
                    Setting::fieldMapping('displayfields')
                        ->subSettings(
                            Setting::formField('markerhover')
                            ->label(_t('AB_bazarcarto_displayfields_markhover_label'))
                            ->default('bf_titre'),
                        ),
                    Setting::checkbox('smallmarker')
                        ->label(_t('AB_bazarcarto_smallmarker_label'))
                        ->default('0')
                        ->checkedValues('1', '0'),
                    Setting::checkbox('scrollwheelzoom')
                        ->label(_t('AB_bazarcarto_zoommolette_label'))
                        ->default('false'),
                    Setting::formField('columnfieldsids')
                        ->label(_t('AB_bazartableau_columnfieldsids_label'))
                        ->hint(_t('AB_bazartableau_columnfieldsids_hint'))
                        ->default('')
                        ->multiple()
                        ->extraFields([
                            'form_id',
                            'created_at',
                            'updated_at',
                            'url',
                        ]),
                    Setting::text('columntitles')
                        ->label(_t('AB_bazartableau_columntitles_label'))
                        ->hint(_t('AB_bazartableau_columntitles_hint'))
                        ->default(''),
                    Setting::checkbox('checkboxfieldsincolumns')
                        ->label(_t('AB_bazartableau_checkboxfieldsincolumns_label'))
                        ->default('true')
                        ->checkedValues('true', 'false'),
                    Setting::checkbox('displayimagesasthumbnails')
                        ->label(_t('AB_bazartableau_displayimagesasthumbnails_label'))
                        ->default('false')
                        ->checkedValues('true', 'false'),
                    Setting::checkbox('displayvaluesinsteadofkeys')
                        ->label(_t('AB_bazartableau_displayvaluesinsteadofkeys_label'))
                        ->default('false')
                        ->checkedValues('true', 'false'),
                    Setting::formField('sumfieldsids')
                        ->label(_t('AB_bazartableau_sumfieldsids_label'))
                        ->hint(_t('AB_bazartableau_sumfieldsids_hint'))
                        ->default('')
                        ->multiple(),
                    Setting::choice('displayadmincol', [
                        '' => _t('NO'),
                        'yes' => _t('YES'),
                        'onlyadmins' => _t('AB_bazartableau_displayadmincol_onlyadmins'),
                    ])
                        ->label(_t('AB_bazartableau_displayadmincol_label'))
                        ->hint(_t('AB_bazartableau_displayadmincol_hint'))
                        ->default(''),
                    Setting::choice('displaycreationdate', [
                        '' => _t('NO'),
                        'yes' => _t('YES'),
                        'onlyadmins' => _t('AB_bazartableau_displayadmincol_onlyadmins'),
                    ])
                        ->label(_t('AB_bazartableau_displaycreationdate_label'))
                        ->default(''),
                    Setting::choice('displaylastchangedate', [
                        '' => _t('NO'),
                        'yes' => _t('YES'),
                        'onlyadmins' => _t('AB_bazartableau_displayadmincol_onlyadmins'),
                    ])
                        ->label(_t('AB_bazartableau_displaylastchangedate_label'))
                        ->default(''),
                    Setting::choice('displayowner', [
                        '' => _t('NO'),
                        'yes' => _t('YES'),
                        'onlyadmins' => _t('AB_bazartableau_displayadmincol_onlyadmins'),
                    ])
                        ->label(_t('AB_bazartableau_displayowner_label'))
                        ->default(''),
                    Setting::text('defaultcolumnwidth')
                        ->label(_t('AB_bazartableau_defaultcolumnwidth_label'))
                        ->hint(_t('AB_bazartableau_defaultcolumnwidth_hint'))
                        ->default(''),
                    Setting::columnsWidth('columnswidth')
                        ->label(_t('AB_bazartableau_columnswidth_label'))
                        ->hint(_t('AB_bazartableau_columnswidth_hint'))
                        ->subSettings(
                            Setting::formField('field')
                            ->label(_t('AB_bazartableau_columnswidth_field_label')),
                            Setting::text('width')
                            ->label(_t('AB_bazartableau_columnswidth_width_label'))
                            ->default(''),
                        ),
                    Setting::checkbox('exportallcolumns')
                        ->label(_t('AB_bazartableau_exportallcolumns_label'))
                        ->default('false'),
                    Setting::choice('tablewith', [
                        '' => _t('AB_BAZAR_MAP_AND_TABLE_TABLEWITH_ALL'),
                        'only-geolocation' => _t('AB_BAZAR_MAP_AND_TABLE_TABLEWITH_ONLY_GEOLOC'),
                        'no-geolocation' => _t('AB_BAZAR_MAP_AND_TABLE_TABLEWITH_NO_GEOLOC'),
                    ])
                        ->label(_t('AB_BAZAR_MAP_AND_TABLE_TABLEWITH_LABEL'))
                        ->default(''),
                ),
        ];
    }

    /**
     * A presentation for every list template this wiki has added of its own: a top-level `core/` override that is no shipped template nor an entry template, which `@core/<file>` renders.
     *
     * @return list<Component>
     */
    private function customTemplateComponents(): array
    {
        $components = [];
        $files = [];
        foreach ($this->getService(CustomTemplateService::class)->overrides() as $override) {
            $file = $override['target'];
            if ($override['namespace'] === CustomTemplateService::CORE_NAMESPACE && !$override['shipped'] && !str_contains($file, '/') && !str_starts_with($file, 'fiche')) {
                $files[] = $file;
            }
        }
        foreach ($files as $file) {
            $name = str_replace('.twig', '', $file);
            $translated = _t('AB_' . $name . '_label');
            $label = $translated === 'AB_' . $name . '_label'
                ? _t('ACTION_BUILDER_TEMPLATE_CUSTOM') . ' ' . $name
                : $translated;

            $components[] = Component::for($name)
                ->writes('entrylist')
                ->pin('template', $file)
                ->category(Category::Lists)
                ->family('other')
                ->custom()
                ->label($label)
                ->icon('layout-list')
                ->previewHeight('450px')
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings());
        }
        foreach ($this->getService(PresentationCatalog::class)->all() as $presentation) {
            if ($presentation->shared || in_array($presentation->name, PresentationCatalog::ENTRY_PRESENTATIONS, true) || in_array($presentation->name . '.twig', $files, true)) {
                continue;
            }
            $component = Component::for('list-template-' . $presentation->name)
                ->writes('entrylist')
                ->pin('template', $presentation->name)
                ->category(Category::Lists)
                ->family($presentation->category)
                ->label($presentation->label)
                ->icon($presentation->icon)
                ->previewHeight('450px')
                ->settings(self::formSetting())
                ->group(self::commonSettings(), self::commonDisplaySettings());
            $components[] = $presentation->custom ? $component->custom() : $component;
        }

        return $components;
    }

    /** The settings every presentation of a list shares. */
    private static function commonSettings(): SettingGroup
    {
        return SettingGroup::named(
            _t('AB_bazar_commons_title'),
            self::querySetting(),
            Setting::choice('search', [
                'true' => _t('AB_attach_yes'),
                'false' => _t('AB_attach_no'),
            ])
                ->label(_t('AB_bazar_commons_search_label'))
                ->withIcon('search'),
            Setting::formField('searchfields')
                ->label(_t('AB_bazar_commons_search_fields_label'))
                ->default('bf_titre')
                ->multiple()
                ->showIf([
                    'search' => 'true',
                ])
                ->onlyFor([
                    'entrylist',
                    'entrymap',
                    'bazarmapandtable',
                ])
                ->exceptFor([
                    'bazarcarousel',
                ]),
            Setting::number('pagination')
                ->label(_t('AB_bazar_commons_pagination_label'))
                ->hint(_t('AB_bazar_commons_pagination_hint'))
                ->exceptFor([
                    'entrymap',
                    'bazarmapandtable',
                    'bazartimeline',
                    'bazarcarousel',
                    'bazarcalendar',
                    'bazartableau',
                ]),
            Setting::number('nb')
                ->label(_t('AB_bazar_commons2_nb_label'))
                ->hint(_t('AB_bazar_commons2_nb_hint')),
            self::colorFieldSetting()
                ->onlyFor([
                    'entrymap',
                    'bazarmapandtable',
                    'entrylist',
                    'bazarcalendar',
                    'bazartableau',
                    'bazarcard',
                    'bazartimeline',
                ]),
            self::iconFieldSetting()
                ->onlyFor([
                    'entrymap',
                    'bazarmapandtable',
                    'entrylist',
                    'bazarcalendar',
                    'bazartimeline',
                    'bazartableau',
                    'bazarcard',
                ]),
            Setting::checkbox('minicalendar')
                ->label(_t('AB_bazar_commons_minical'))
                ->default('false')
                ->onlyFor([
                    'bazarcalendar',
                ]),
            Setting::checkbox('showexportbuttons')
                ->label(_t('AB_bazar_commons2_showexportbuttons'))
                ->default('0')
                ->exceptFor([
                    'bazarcarousel',
                    'bazarcalendar',
                ])
                ->checkedValues('1', '0'),
            Setting::checkbox('showmapinlistview')
                ->label(_t('AB_bazar_commons2_showmapinlistview_label'))
                ->hint(_t('AB_bazar_commons2_showmapinlistview_hint'))
                ->default('0')
                ->exceptFor([
                    'entrymap',
                    'bazarmapandtable',
                ])
                ->checkedValues('1', '0'),
        )->width('33%');
    }

    /** ...and the second block, which is about how the entries are displayed. */
    private static function commonDisplaySettings(): SettingGroup
    {
        $settings = array_merge(self::facetSettings(), [
            self::ownEntriesSetting(),
            Setting::choice('origin', [
                'all' => _t('AB_bazar_commons2_origin_all'),
                'local' => _t('AB_bazar_commons2_origin_local'),
                'remote' => _t('AB_bazar_commons2_origin_remote'),
            ])
                ->label(_t('AB_bazar_commons2_origin_label'))
                ->hint(_t('AB_bazar_commons2_origin_hint'))
                ->default('all'),
            Setting::choice('datefilter', [
                'futur' => _t('AB_bazar_commons2_filter_on_date_future'),
                'past' => _t('AB_bazar_commons2_filter_on_date_past'),
                'today' => _t('AB_bazar_commons2_filter_on_date_today'),
                '>-1M' => _t('AB_bazar_commons2_filter_on_date_for_one_month'),
                '>-0D&<+1M' => _t('AB_bazar_commons2_filter_on_date_on_current_month'),
                '>-2Y' => _t('AB_bazar_commons2_filter_on_date_for_two_years'),
                '>-7D&<+7D' => _t('AB_bazar_commons2_filter_on_date_one_week_more_and_less'),
            ])
                ->label(_t('AB_bazar_commons2_filter_on_date'))
                ->hint(_t('AB_bazar_commons2_filter_index')),
            Setting::formField('field')
                ->label(_t('AB_bazar_facettes_field_label'))
                ->default('')
                ->exceptFor([
                    'entrymap',
                    'bazarannuaire',
                    'bazarcalendar',
                    'bazarcarousel',
                ])
                ->extraFields([
                    'form_id',
                    'created_at',
                    'updated_at',
                ])
                ->raw('intro', '<h3>' . _t('AB_bazar_sort') . '</h3>'),
            Setting::choice('order', [
                'asc' => _t('AB_bazar_commons2_ordre_option_asc'),
                'desc' => _t('AB_bazar_commons2_ordre_option_desc'),
            ])
                ->label(_t('AB_bazar_commons2_ordre_label'))
                ->default('asc')
                ->exceptFor([
                    'entrymap',
                    'bazarannuaire',
                    'bazarcalendar',
                ]),
            Setting::sortFields('sortfields')
                ->exceptFor([
                    'entrymap',
                    'bazarannuaire',
                    'bazarcalendar',
                    'bazarcarousel',
                ])
                ->raw('intro', '<center><h4>' . _t('AB_bazar_sort_dynamique') . '</h4></center>')
                ->raw('btn-label-add', _t('AB_bazar_sort_add_field'))
                ->subSettings(
                    Setting::formField('field')
                    ->label(_t('AB_bazar_facettes_field_label'))
                    ->extraFields([
                        'created_at',
                        'updated_at',
                    ]),
                    Setting::text('title')
                    ->label(_t('AB_bazar_facettes_title_label')),
                ),
        ]);

        return SettingGroup::named(_t('AB_bazar_commons2_title'), ...$settings)->width('33%');
    }

    protected bool $debug = false;

    public function formatArguments($arg)
    {
        $entryManager = $this->getService(EntryManager::class);

        $get = $this->getRequest()->query;
        $iconField = $get->get('iconfield') ?? $arg['iconfield'] ?? null;

        $icon = $get->get('icon') ?? $arg['icon'] ?? $get->get('icons') ?? $arg['icons'] ?? null;
        $iconAlreadyDefined = ($icon == $this->params->get('baz_marker_icon') || is_array($icon));
        if (!$iconAlreadyDefined) {
            if (!empty($icon)) {
                try {
                    $tabparam = $entryManager->getMultipleParameters($icon, ',', '=');
                    if (count($tabparam) > 0 && !empty($iconField)) {
                        foreach ($tabparam as $key => $data) {
                            $tabparam[$data] = $key;
                        }
                        $icon = $tabparam;
                    } else {
                        $icon = trim(array_values($tabparam)[0]);
                    }
                } catch (ParsingMultipleException $th) {
                    throw new \Exception('action entrylist : le paramètre icon est mal rempli.<br />Il doit être de la forme icon="nomIcone1=valeur1, nomIcone2=valeur2"<br/>(' . $th->getMessage() . ')');
                }
            } else {
                $icon = $this->params->get('baz_marker_icon');
            }
        }

        $colorField = $get->get('colorfield') ?? $arg['colorfield'] ?? null;

        $color = $get->get('color') ?? $get->get('colors') ?? $arg['colors'] ?? $arg['color'] ?? null;
        $colorAlreadyDefined = ($color == $this->params->get('baz_marker_color') || is_array($color));
        if (!$colorAlreadyDefined) {
            if (!empty($color)) {
                try {
                    $tabparam = $entryManager->getMultipleParameters($color, ',', '=');
                    if (count($tabparam) > 0 && !empty($colorField)) {
                        foreach ($tabparam as $key => $data) {
                            $tabparam[$data] = $key;
                        }
                        $color = $tabparam;
                    } else {
                        $color = trim(array_values($tabparam)[0]);
                    }
                } catch (ParsingMultipleException $th) {
                    throw new \Exception('action entrylist : le paramètre color est mal rempli.<br />Il doit être de la forme color="couleur1=valeur1, couleur2=valeur2"<br/>(' . $th->getMessage() . ')');
                }
            } else {
                $color = $this->params->get('baz_marker_color');
            }
        }

        $template = $get->get('template') ?? $arg['template'] ?? null;
        if ($template) {
            $template = htmlspecialchars(basename((string)$template));
        }
        $configuredTemplate = $this->params->get('default_bazar_template');
        $template = $template ?: (is_string($configuredTemplate) ? $configuredTemplate : '');

        if (isset($arg['displayfields']) && is_array($arg['displayfields'])) {
            $displayFields = $arg['displayfields'];
        } else {
            $displayFields = [];
            foreach (explode(',', $arg['displayfields'] ?? '') as $field) {
                $values = explode('=', $field);
                if (count($values) == 2) {
                    $displayFields[$values[0]] = $values[1];
                }
            }
        }

        $bareTemplate = (string)preg_replace('/\.(twig|tpl\.html)$/', '', (string)$template);
        $searchfields = $this->formatArray($arg['searchfields'] ?? null);
        $searchfields = empty($searchfields) ? [PageBody::TITLE] : $searchfields;

        $agendaMode = (!empty($arg['agenda']) || !empty($arg['datefilter']) || str_starts_with($template, 'agenda'));

        $search = in_array($arg['search'] ?? null, ['true', true, '1', 1, 'dynamic'], true) ? 'true' : null;

        $blogMode = $bareTemplate === 'blog';
        $requestedSort = self::requestedSort($get->get('sort'));
        $order = $requestedSort[1] ?? $get->get('order') ?? $arg['order'] ?? ((empty($arg['field']) && ($agendaMode || $blogMode)) ? 'desc' : 'asc');
        $sortField = $requestedSort[0] ?? $get->get('field') ?? $arg['field'] ?? ($agendaMode ? 'bf_date_debut_evenement' : ($blogMode ? 'created_at' : PageBody::TITLE));

        $vSearchManager = $this->getService(SearchManager::class);

        $vKeywords = $vSearchManager->aggregateKeywords($arg['keywords'] ?? null, CurrentRequest::input($this->getRequest(), 'q'), CurrentRequest::input($this->getRequest(), 'keywords'));

        $formatted = [
            'user' => $arg['user'] ?? ((isset($arg['filteruserasowner']) && $arg['filteruserasowner'] == 'true') ?
                $this->getService(AuthenticationService::class)->getLoggedUserName() : null),

            'id' => $arg['id'] ?? $get->get('id') ?? null,

            'refresh' => $this->formatBoolean($get->all(), false, 'refresh'),

            'queries' => $vSearchManager->aggregateQueries($arg, $get->all()),
            'keywords' => $vKeywords,
            'fixedKeywords' => $vSearchManager->aggregateKeywords($arg['keywords'] ?? null),
            'dateMin' => $this->formatDateMin($get->get('period') ?? $arg['period'] ?? null),

            'random' => $this->formatBoolean($arg, false, 'random'),
            'order' => $order,
            'field' => $sortField,
            'sortfields' => $this->formatArray($get->get('sortfields') ?? $arg['sortfields'] ?? []),
            'sortfieldstitles' => $this->formatArray($get->get('sortfieldstitles') ?? $arg['sortfieldstitles'] ?? []),

            'nb' => $arg['nb'] ?? null,

            'pagination' => $arg['pagination'] ?? null,

            'fieldmapping' => $arg['fieldmapping'] ?? null,

            'agenda' => $arg['datefilter'] ?? $arg['agenda'] ?? null,
            'datefilter' => $arg['datefilter'] ?? $arg['agenda'] ?? null,

            'displayfields' => $displayFields,

            'necessary_fields' => $this->formatArray($get->get('necessaryfields') ?? $arg['necessaryfields'] ?? $get->get('necessary_fields') ?? $arg['necessary_fields'] ?? []),
            'extrafields' => $this->formatBoolean($arg, false, 'extrafields'),

            'template' => $template,

            'managementbar' => $this->formatBoolean($arg, true, 'managementbar'),

            'resetfiltersbutton' => $this->formatBoolean($arg, false, 'resetfiltersbutton'),

            'showexportbuttons' => $this->formatBoolean($arg, false, 'showexportbuttons'),

            'search' => $search,
            'searchfields' => $searchfields,

            'shownumentries' => $this->formatBoolean($arg, false, 'shownumentries'),

            'filtersresultnb' => $this->formatBoolean($arg, true, 'filtersresultnb'),

            'class' => $arg['class'] ?? '',

            'columns' => $arg['columns'] ?? null,

            'groups' => $this->formatArray($get->get('groups') ?? $arg['groups'] ?? null),
            'titles' => $this->formatArray($get->get('groupstitles') ?? $arg['groupstitles'] ?? $get->get('titles') ?? $arg['titles'] ?? null),

            'groupsexpanded' => $this->formatBoolean($get->get('groupsexpanded') ?? $arg, true, 'groupsexpanded'),

            'groupicons' => $this->formatArray($arg['groupicons'] ?? null),

            'filtertext' => $this->formatBoolean($arg, false, 'filtertext'),

            'filterposition' => $get->get('filterposition') ?? $arg['filterposition'] ?? 'right',
            'filtercolsize' => $get->get('filtercolsize') ?? $arg['filtercolsize'] ?? '3',

            'iconprefix' => $get->has('iconprefix') ? trim($get->getString('iconprefix')) : (isset($arg['iconprefix']) ? trim($arg['iconprefix']) : ($this->params->get('baz_marker_icon_prefix') ?? '')),
            'iconfield' => $iconField,
            'icon' => $icon,

            'colorfield' => $colorField,
            'color' => $color,

            'isInIframe' => WikiUrls::iframeSuffixFor(),

            'selectedID' => $get->get('selectedID'),
        ];

        return $this->getService(TemplateDataFactory::class)->prepare(
            (string)$formatted['template'],
            array_merge($arg, $formatted)
        );
    }

    /** @return string */
    public function run()
    {
        $this->debug = (bool)$this->getService(RuntimeConfig::class)->getValue('debug');

        $bazarListService = $this->getService(BazarListService::class);
        $vForms = $bazarListService->getForms($this->arguments);

        $entries = $bazarListService->getEntries($this->arguments, $vForms);
        $facetScope = $this->arguments['keywords'] === $this->arguments['fixedKeywords']
            ? $entries
            : $bazarListService->getEntries(['keywords' => $this->arguments['fixedKeywords']] + $this->arguments, $vForms);
        $filters = $bazarListService->getFilters($this->arguments, $facetScope, $vForms, true, $entries);
        if ($this->isExported()) {
            unset($filters['owner'], $filters['user']);
        }
        $entries = $bazarListService->filterEntriesOnFacets($entries, null, $filters);

        $listIndex = $this->getService(ListIndex::class)->next();
        $this->arguments['listindex'] = $listIndex;

        $this->getService(AssetRegistry::class)->addJsFile('javascripts/bazar.js', true, true);

        $sortOptions = $this->sortOptions();
        $showToolbar = !empty($this->arguments['search']) || $sortOptions !== [];
        $browserIndex = $this->isExported() ? $this->browserIndex($entries, $filters, $sortOptions, $showToolbar) : null;
        $query = $this->getRequest()->query;

        return $this->render('@core/entries/index.twig', [
            'listId' => $listIndex,
            'showToolbar' => $showToolbar,
            'sortOptions' => $sortOptions,
            'currentSort' => $this->arguments['field'] . ':' . $this->arguments['order'],
            'searchedKeywords' => (string)($query->get('keywords') ?? $query->get('q') ?? ''),
            'filters' => $filters,
            'entries' => $entries,
            'renderedEntries' => $this->renderEntries($entries, $filters, $vForms),
            'numEntries' => count($entries),
            'param' => $this->arguments,
            'params' => $this->arguments,
            'keywords' => $this->arguments['keywords'],
            'pageTag' => $this->getService(PageContext::class)->getTag(),
            'forms' => $vForms,
            'selectedID' => $this->arguments['selectedID'] ?? null,
            'facet' => $this->getRequest()->query->all()['facet'] ?? null,
            'facetForm' => $this->facetForm($showToolbar),
            'browserIndex' => $browserIndex,
        ]);
    }

    /** Whether the list is drawn for an export, where no server answers its filters. */
    private function isExported(): bool
    {
        return $this->getRequest()->attributes->getBoolean(YesWikiRuntime::STATIC_SITE);
    }

    /**
     * What entry-list-browser.js filters, sorts and pages the list with; null when the list offers nothing to change.
     *
     * @param list<array<string, mixed>>                $entries
     * @param array<array-key, array<string, mixed>>    $filters
     * @param list<array{value: string, label: string}> $sortOptions
     *
     * @return array<string, mixed>|null
     */
    private function browserIndex(array $entries, array $filters, array $sortOptions, bool $showToolbar): ?array
    {
        $perPage = max(0, (int)($this->arguments['pagination'] ?? 0));
        $this->arguments['pagination'] = null;
        if ($filters === [] && !$showToolbar && ($perPage === 0 || count($entries) <= $perPage)) {
            return null;
        }
        $searched = array_values(array_diff(
            array_unique([...$this->arguments['searchfields'], PageBody::TITLE, 'bf_titre']),
            ['owner', 'user']
        ));
        $this->getService(AssetRegistry::class)->addJsFile('javascripts/entry-list-browser.js');
        $index = $this->getService(BazarListService::class)->browserIndex(
            $entries,
            $filters,
            array_column($sortOptions, 'value'),
            fn (array $entry): string => empty($this->arguments['search']) ? '' : $this->searchedText($entry, $searched)
        );

        return $index + [
            'perPage' => $perPage,
            'pagesShown' => $this->configuredDelta(),
            'labels' => [
                'previous' => _t('BAZ_PRECEDENT'),
                'next' => _t('BAZ_SUIVANT'),
                'one' => _t('BAZ_FICHE_CORRESPONDANT_FILTRES'),
                'many' => _t('BAZ_FICHES_CORRESPONDANTES_FILTRES'),
                'none' => _t('BAZ_NO_RESULT'),
                'count' => _t('BAZ_IL_Y_A') . ' %d ' . _t('BAZ_FICHES'),
                'countOne' => _t('BAZ_IL_Y_A') . ' %d ' . _t('BAZ_FICHE'),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string>         $fields
     */
    private function searchedText(array $entry, array $fields): string
    {
        $words = [];
        foreach ($fields as $field) {
            $value = $entry[$field] ?? null;
            $choices = $this->fieldOf($entry, $field);
            if ($choices instanceof EmailField) {
                continue;
            }
            if (is_scalar($value)) {
                $words[] = strip_tags((string)$value);
            }
            if ($choices instanceof EnumField && !empty($value)) {
                $held = is_array($value) ? array_map('strval', $value) : explode(',', (string)$value);
                array_push($words, ...array_values(array_map('strval', array_intersect_key($choices->getOptions(), array_flip($held)))));
            }
        }

        return implode(' ', array_unique(array_filter($words, static fn (string $word): bool => $word !== '')));
    }

    /** @return array{0?: string, 1?: string} the field and order a `sort=field:order` query asks for */
    private static function requestedSort(mixed $sort): array
    {
        if (!is_string($sort) || preg_match('/^([A-Za-z0-9_.-]+):(asc|desc)$/', $sort, $matches) !== 1) {
            return [];
        }

        return [$matches[1], $matches[2]];
    }

    /** @return list<array{value: string, label: string}> each of the action's sortfields, ascending then descending */
    private function sortOptions(): array
    {
        $titles = $this->arguments['sortfieldstitles'] ?? [];
        $options = [];
        foreach ($this->arguments['sortfields'] ?? [] as $index => $field) {
            $field = trim((string)$field);
            if ($field === '') {
                continue;
            }
            $label = trim((string)($titles[$index] ?? '')) ?: $field;
            $options[] = ['value' => "{$field}:asc", 'label' => _t('SORT_FIELD_ASC', ['label' => $label])];
            $options[] = ['value' => "{$field}:desc", 'label' => _t('SORT_FIELD_DESC', ['label' => $label])];
        }

        return $options;
    }

    /**
     * Where checking a facet goes, in the two spellings the form needs; with the toolbar, the search and the sort travel in the toolbar's own fields.
     *
     * @return array{url: string, action: string, params: array<string, string>}
     */
    private function facetForm(bool $withToolbar): array
    {
        $excluded = $withToolbar ? self::LIST_STATE_KEYS : ['facet', 'pageID'];
        $uri = $this->getRequest()->getRequestUri();
        [$path, $queryString] = array_pad(explode('?', $uri, 2), 2, '');
        $kept = array_values(array_filter(
            explode('&', (string)$queryString),
            static fn (string $part): bool => $part !== ''
                && !in_array((string)preg_replace('/\[.*$/', '', urldecode(explode('=', $part, 2)[0])), $excluded, true)
        ));

        $params = [];
        foreach ($kept as $part) {
            [$name, $value] = array_pad(explode('=', $part, 2), 2, '');
            $params[urldecode($name)] = urldecode((string)$value);
        }

        return [
            'url' => $path . ($kept === [] ? '' : '?' . implode('&', $kept)),
            'action' => $path,
            'params' => $params,
        ];
    }

    /**
     * @param array<array<string, mixed>> $entries
     * @param array<string, mixed>        $filters
     * @param array<mixed>                $pForms  the forms the entries belong to, keyed by form id
     */
    private function renderEntries(array $entries, array $filters = [], array $pForms = []): string
    {
        $showNumEntries = count($entries) === 0 || $this->arguments['shownumentries'];
        $templateName = (string)preg_replace('/\.tpl\.html$/', '', $this->arguments['template']);
        if (strpos($templateName, '.html') === false && strpos($templateName, '.twig') === false) {
            $templateName = $templateName . '.twig';
        }
        $this->arguments['template'] = $templateName;
        $data = [];
        $data['entries'] = $entries;
        $data['resultsInfo'] = $showNumEntries ? '<div class="alert alert-info"' . ($this->isExported() ? ' data-yw-list-count' : '') . '>' . _t('BAZ_IL_Y_A') . ' ' . count($data['entries']) . ' ' . (count($data['entries']) <= 1 ? _t('BAZ_FICHE') : _t('BAZ_FICHES')) . '</div>' : '';
        $data['params'] = $this->arguments;
        $data['pager_links'] = '';
        $data['filters'] = $filters;
        $data['forms'] = $pForms;

        if (!empty($this->arguments['pagination']) && $this->arguments['pagination'] > 0) {
            $query = $this->getRequest()->query->all();
            unset($query['wiki']);
            $paginationUrl = (string)strtok($this->getRequest()->getRequestUri(), '?');

            $paginator = new Paginator(
                $data['entries'],
                (int)$this->arguments['pagination'],
                Paginator::pageFromQuery($query),
                $this->configuredDelta()
            );

            $data['entries'] = $paginator->getPageData();
            $links = $paginator->renderLinks($paginationUrl, $query, [
                'prev' => _t('BAZ_PRECEDENT'),
                'next' => _t('BAZ_SUIVANT'),
            ]);
            $data['pager_links'] = $links === ''
                ? ''
                : '<div class="bazar_numero yw-text-center" hx-boost="true" hx-target="#entry-list-results-' . $this->arguments['listindex'] . '" hx-select="#entry-list-results-' . $this->arguments['listindex'] . '" hx-swap="outerHTML show:top"><ul class="yw-pagination">' . $links . '</ul></div>';
        }

        $data['entries'] = $this->getService(EntryOrigin::class)->describeAll($data['entries']);

        try {
            return $this->renderWith($templateName, $data, $pForms);
        } catch (TemplateNotFound $e) {
            $alert = $this->getService(AclService::class)->isAdmin() ? '<div class="alert alert-danger">' . $e->getMessage() . '</div>' : '';
            $configured = $this->params->get('default_bazar_template');
            $fallback = is_string($configured) && $configured !== '' ? $configured : 'liste_accordeon.twig';
            if ($fallback === $templateName) {
                return '<div class="alert alert-danger">' . $e->getMessage() . '</div>';
            }
            $this->arguments['template'] = $fallback;
            $data['params'] = $this->arguments;
            try {
                return $alert . $this->renderWith($fallback, $data, $pForms);
            } catch (TemplateNotFound) {
                return '<div class="alert alert-danger">' . $e->getMessage() . '</div>';
            }
        }
    }

    /**
     * The list drawn by one template, whichever renderer owns it.
     *
     * @param array<string, mixed> $data
     * @param array<mixed>         $pForms
     */
    private function renderWith(string $templateName, array $data, array $pForms): string
    {
        $templateBaseName = preg_replace('/\.(twig|tpl\.html)$/', '', $templateName);
        $warning = $this->missingRoleWarning((string)$templateBaseName, $pForms);
        if ($templateBaseName === 'table' && !empty($this->arguments['columnfieldsids'])) {
            $data['params'] += self::TABLE_COLUMNS_DEFAULTS;

            return $warning . $this->renderTableau($data) . $data['pager_links'];
        }
        if (PresentationRenderer::knows($templateName)) {
            return $warning . $this->getService(PresentationRenderer::class)
                ->render($templateName, $this->itemsFrom($data['entries']), $this->arguments)
                . $data['pager_links'];
        }
        if ($templateBaseName === 'tableau') {
            return $warning . $this->renderTableau($data);
        }
        if ($this->getService(PresentationCatalog::class)->isCustomServer((string)$templateBaseName)) {
            return $warning . $this->render("@core/presentations/{$templateBaseName}.twig", [
                'items' => array_map(static fn (Item $item): array => $item->toArray(), $this->itemsFrom($data['entries'])),
                'params' => $this->arguments,
            ]) . $data['pager_links'];
        }
        if (in_array($templateBaseName, PresentationCatalog::ENTRY_PRESENTATIONS, true)) {
            return $warning . $this->renderEntryPresentation((string)$templateBaseName, $data['entries'], $pForms);
        }

        return $warning . $this->render("@core/{$templateName}", $data);
    }

    /**
     * An alert naming the roles none of the listed forms can answer, or '' when they can.
     *
     * @param array<int|string, mixed>|string $forms
     */
    private function missingRoleWarning(string $templateBaseName, $forms): string
    {
        $required = $this->getService(PresentationCatalog::class)->requiredRoles($templateBaseName);
        if ($required === [] || !is_array($forms) || empty($forms)) {
            return '';
        }

        $resolver = $this->getService(FieldRoleResolver::class);
        $missing = array_filter(
            $required,
            fn (string $role) => empty(array_filter($forms, fn ($form) => is_array($form) && $resolver->field($form, $role) !== null))
        );
        if (empty($missing)) {
            return '';
        }

        return $this->render('@core/alert-message.twig', [
            'type' => 'warning',
            'message' => _t('BAZ_LIST_MISSING_ROLE', ['roles' => implode(', ', $missing)]),
        ]);
    }

    /**
     * Data preparation for tableau.twig.
     *
     * @param array<string,mixed> $data the uniform bazar template data (entries, params, resultsInfo, ...)
     */
    private function renderTableau(array $data): string
    {
        /** @var FormManager $formManager */
        $formManager = $this->getService(FormManager::class);
        $entries = $data['entries'];
        $params = $data['params'];

        $prefix = '';
        $colors = [];
        $icons = [];
        $columnsInfo = [];
        $sanitizedParams = [];
        /** @var array<mixed> $optionsIfDisplayvaluesinsteadofkeys */
        $optionsIfDisplayvaluesinsteadofkeys = [];
        $sumFieldsIds = [];
        $averageFieldsIds = [];

        if (count($entries) > 0) {
            $formId = $entries[array_key_first($entries)]['form_id'] ?? null;
            $form = $formManager->getOne($formId);
            if (!empty($form)) {
                $fields = $form['prepared'];

                $listParams = [];
                foreach (['columntitles', 'columnfieldsids', 'sumfieldsids', 'averagefieldsids'] as $paramKey) {
                    $tmp = (isset($params[$paramKey]) && is_string($params[$paramKey])) ? $params[$paramKey] : '';
                    $listParams[$paramKey] = array_filter(
                        array_map('trim', explode(',', trim($tmp))),
                        function ($name) {
                            return !empty($name);
                        }
                    );
                }
                $columnTitlesNames = $listParams['columntitles'];
                $columnFieldsIdsRaw = $listParams['columnfieldsids'];
                $sumFieldsIds = $listParams['sumfieldsids'];
                $averageFieldsIds = $listParams['averagefieldsids'];

                $checkboxFieldsInColumns = $params['checkboxfieldsincolumns'] ?? null;
                $checkboxFieldsInColumns = !in_array($checkboxFieldsInColumns, ['0', 0, false, 'false', 'non'], true);

                foreach (['displayadmincol', 'displaycreationdate', 'displaylastchangedate', 'displayowner'] as $paramName) {
                    $paramValue = (!empty($params[$paramName]) && in_array($params[$paramName], ['yes', 'onlyadmins'], true)) ? $params[$paramName] : false;
                    switch ($paramValue) {
                        case 'onlyadmins':
                            $paramValue = $this->getService(AclService::class)->isAdmin();
                            break;
                        case 'yes':
                            $paramValue = true;
                            break;
                        default:
                            $paramValue = false;
                            break;
                    }
                    $sanitizedParams[$paramName] = $paramValue;
                }
                foreach (['displayvaluesinsteadofkeys', 'exportallcolumns', 'displayimagesasthumbnails'] as $paramName) {
                    $sanitizedParams[$paramName] = isset($params[$paramName]) && filter_var($params[$paramName], FILTER_VALIDATE_BOOLEAN);
                }

                $sanitizedParams['columnswidth'] = [];
                if (isset($params['columnswidth']) && is_string($params['columnswidth'])) {
                    foreach (explode(',', $params['columnswidth']) as $columnInfo) {
                        $columnInfoExtracted = explode('=', $columnInfo);
                        if (!empty($columnInfoExtracted[0]) && !empty($columnInfoExtracted[1])) {
                            $sanitizedParams['columnswidth'][$columnInfoExtracted[0]] = $columnInfoExtracted[1];
                        }
                    }
                }

                if (empty($columnFieldsIdsRaw)) {
                    foreach ($fields as $field) {
                        foreach ($this->tableauFieldCols($field, $checkboxFieldsInColumns, $sanitizedParams['displayimagesasthumbnails']) as $col) {
                            $columnsInfo[] = $col;
                        }
                        $this->tableauCollectOptions($field, $optionsIfDisplayvaluesinsteadofkeys, $sanitizedParams);
                    }
                } else {
                    foreach ($columnFieldsIdsRaw as $fieldId) {
                        $field = $formManager->findFieldFromNameOrPropertyName($fieldId, $formId);
                        if (!empty($field)) {
                            foreach ($this->tableauFieldCols($field, $checkboxFieldsInColumns, $sanitizedParams['displayimagesasthumbnails']) as $col) {
                                $columnsInfo[] = $col;
                            }
                            $this->tableauCollectOptions($field, $optionsIfDisplayvaluesinsteadofkeys, $sanitizedParams);
                        } elseif ($fieldId === PageBody::TITLE) {
                            $columnsInfo[] = [
                                'propertyName' => PageBody::TITLE,
                                'title' => _t('BAZ_TITREANNONCE'),
                                'key' => null,
                                'mapFieldId' => null,
                            ];
                        }
                    }
                    if ($sanitizedParams['exportallcolumns']) {
                        $alreadyDefinedPropertyNames = array_map(function ($col) {
                            return $col['propertyName'];
                        }, $columnsInfo);
                        foreach ($fields as $field) {
                            $fieldPropertyName = $field->getPropertyName();
                            if (!empty($fieldPropertyName) && !in_array($fieldPropertyName, $alreadyDefinedPropertyNames)) {
                                foreach ($this->tableauFieldCols($field, $checkboxFieldsInColumns, $sanitizedParams['displayimagesasthumbnails']) as $col) {
                                    $columnsInfo[] = array_merge($col, ['not-visible' => true]);
                                }
                                $this->tableauCollectOptions($field, $optionsIfDisplayvaluesinsteadofkeys, $sanitizedParams);
                            }
                        }
                    }
                }

                foreach ([
                    'displaycreationdate' => ['fieldName' => 'created_at', 'translationKey' => 'BAZ_DATE_CREATION'],
                    'displaylastchangedate' => ['fieldName' => 'updated_at', 'translationKey' => 'BAZ_DATE_MAJ'],
                    'displayowner' => ['fieldName' => 'owner', 'translationKey' => 'TEMPLATE_OWNER'],
                ] as $paramName => $extraCol) {
                    if (!empty($sanitizedParams[$paramName])) {
                        $columnsInfo[] = [
                            'propertyName' => $extraCol['fieldName'],
                            'title' => _t($extraCol['translationKey']),
                            'key' => null,
                            'mapFieldId' => null,
                        ];
                    }
                }

                foreach ($columnTitlesNames as $key => $value) {
                    if (isset($columnsInfo[$key])) {
                        $columnsInfo[$key]['title'] = $value;
                    }
                }

                if (!$this->getService(AclService::class)->isAdmin()) {
                    $displayedPropertyNames = array_column($columnsInfo, 'propertyName');
                    foreach ($entries as $index => $entry) {
                        $entryFormId = $entry['form_id'];
                        if (strval($entryFormId) != strval(intval($entryFormId))) {
                            unset($entries[$index]);
                        } else {
                            $entryForm = $formManager->getOne($entryFormId);
                            if (empty($entryForm['prepared'])) {
                                unset($entries[$index]);
                            } else {
                                foreach ($entryForm['prepared'] as $field) {
                                    if (empty($field->getPropertyName()) || !in_array($field->getPropertyName(), $displayedPropertyNames, true)) {
                                        continue;
                                    }
                                    if ($field instanceof EmailField && !$field->canRead($entries[$index], null)) {
                                        $entries[$index][$field->getPropertyName()] = '***@***.***';
                                    } elseif (empty(trim($field->renderStaticIfPermitted($entry) ?? ''))) {
                                        $entries[$index][$field->getPropertyName()] = '';
                                    }
                                }
                            }
                        }
                    }
                }

                foreach ($entries as $entry) {
                    $colors[$entry['tag']] = $this->getService(EntryDisplay::class)->customValueFor($params['color'] ?? null, $params['colorfield'] ?? null, $entry, '');
                    $icons[$entry['tag']] = $this->getService(EntryDisplay::class)->customValueFor($params['icon'] ?? null, $params['iconfield'] ?? null, $entry, '');
                }
            } else {
                $prefix = $this->render('@core/alert-message.twig', [
                    'type' => 'danger',
                    'message' => _t('BAZ_NO_FORMS_FOUND'),
                ]);
            }
        }

        return $prefix . $this->render('@core/tableau.twig', [
            'infoRes' => $data['resultsInfo'],
            'params' => $params,
            'columnsInfo' => $columnsInfo,
            'titleFieldName' => $this->getService(FormPropertiesService::class)->titleFieldName($form ?? null),
            'entries' => $entries,
            'sumFieldsIds' => $sumFieldsIds,
            'averageFieldsIds' => $averageFieldsIds,
            'displayadmincol' => $sanitizedParams['displayadmincol'] ?? null,
            'displayvaluesinsteadofkeys' => $sanitizedParams['displayvaluesinsteadofkeys'] ?? null,
            'optionsIfDisplayvaluesinsteadofkeys' => $optionsIfDisplayvaluesinsteadofkeys,
            'colors' => $colors,
            'icons' => $icons,
            'columnswidth' => $sanitizedParams['columnswidth'] ?? [],
        ]);
    }

    /**
     * The map or the calendar, drawn in the browser from what the server sends: one marker or one event per entry.
     *
     * @param array<array<string, mixed>> $entries
     * @param array<mixed>                $forms
     */
    private function renderEntryPresentation(string $name, array $entries, array $forms): string
    {
        $view = ['params' => $this->arguments, 'listId' => $this->arguments['listindex'] ?? 0];
        if ($name === 'calendar') {
            return $this->render('@core/presentations/calendar.twig', $view + ['calendar' => $this->calendarSetup($entries)]);
        }
        $view['map'] = $this->mapSetup($entries, $forms);
        if ($name === 'map-and-table') {
            $located = array_column($view['map']['points'], 'tag');
            $tabled = ($this->arguments['tablewith'] ?? '') === 'no-geolocation'
                ? array_values(array_filter($entries, static fn (array $entry): bool => !in_array($entry['tag'] ?? '', $located, true)))
                : $entries;
            $view['table'] = $this->renderTableau([
                'entries' => $tabled,
                'params' => $this->arguments + self::TABLE_COLUMNS_DEFAULTS,
                'resultsInfo' => '',
            ]);
        }

        return $this->render("@core/presentations/{$name}.twig", $view);
    }

    /**
     * @param array<array<string, mixed>> $entries
     * @param array<mixed>                $forms
     *
     * @return array<string, mixed> what entry-map.js needs: the background, the controls, and one point per located entry
     */
    private function mapSetup(array $entries, array $forms): array
    {
        $params = $this->arguments;
        $field = (string)($params['geolocationfield'] ?? 'bf_geolocation');
        $hover = $params['displayfields']['markerhover'] ?? null;
        $points = [];
        foreach ($entries as $entry) {
            $place = is_array($entry[$field] ?? null) ? $entry[$field] : [];
            $located = is_numeric($place['latitude'] ?? null) && is_numeric($place['longitude'] ?? null);
            $geometries = self::readableGeometries($place['geometries'] ?? null);
            if (!$located && $geometries === null) {
                continue;
            }
            $tag = (string)($entry['tag'] ?? '');
            $title = (string)($entry['title'] ?? $entry['bf_titre'] ?? $tag);
            $points[] = array_filter([
                'tag' => $tag,
                'lat' => $located ? (float)$place['latitude'] : null,
                'lng' => $located ? (float)$place['longitude'] : null,
                'title' => $title,
                'hover' => $this->slotText($entry, is_string($hover) ? $hover : null) ?? $title,
                'url' => $this->getService(UrlFormatter::class)->href('', $tag),
                'color' => $this->itemColor($entry),
                'icon' => $this->markerIcon($entry),
                'geometries' => $geometries,
            ], static fn ($value) => $value !== null);
        }

        $small = $this->formatBoolean($params['smallmarker'] ?? false, false);
        $popupFromData = ($params['popuptemplate'] ?? '') === '_map_popup_from_data.twig';

        return [
            'points' => $points,
            'center' => [(float)($params['latitude'] ?? 0), (float)($params['longitude'] ?? 0)],
            'zoom' => (int)($params['zoom'] ?? 5),
            'provider' => (string)($params['provider'] ?? 'OpenStreetMap.Mapnik'),
            'credentials' => $this->providerCredentials(),
            'providers' => array_values(array_filter(array_map('trim', (array)($params['providers'] ?? [])))),
            'layers' => array_values(array_filter(array_map('trim', (array)($params['layers'] ?? [])))),
            'scrollWheelZoom' => $this->formatBoolean($params['zoom_molette'] ?? false, false),
            'zoomControl' => $this->formatBoolean($params['navigation'] ?? true, true),
            'fullscreen' => $this->formatBoolean($params['fullscreen'] ?? true, true),
            'cluster' => $this->formatBoolean($params['cluster'] ?? false, false),
            'marker' => [
                'className' => 'bazar-marker' . ($small ? '' : ' xl'),
                'iconSize' => $small ? [15, 20] : [35, 46],
                'iconAnchor' => $small ? [8, 19] : [18, 45],
                'popupAnchor' => $small ? [0, -19] : [0, -45],
            ],
            'display' => in_array($params['entrydisplay'] ?? '', ['popup', 'modal', 'newtab', 'direct'], true) ? $params['entrydisplay'] : 'sidebar',
            'excludeFields' => $this->popupExcludedFields($forms, $popupFromData ? ($params['necessary_fields'] ?? []) : ($params['popupselectedfields'] ?? [])),
            'entryButton' => $popupFromData,
        ];
    }

    /** @return array<string, string>|null the key a paid background asks for, in the spelling its provider reads */
    private function providerCredentials(): ?array
    {
        $id = (string)($this->arguments['providerid'] ?? '');
        $pass = (string)($this->arguments['providerpass'] ?? '');
        if ($id === '' || $pass === '') {
            return null;
        }

        return ($this->arguments['provider'] ?? '') === 'MapBox'
            ? ['id' => $id, 'accessToken' => $pass]
            : ['app_id' => $id, 'app_code' => $pass];
    }

    /** The stored geometries when they are a readable FeatureCollection, or null so that one broken entry leaves the others drawn. */
    private static function readableGeometries(mixed $stored): ?object
    {
        if (!is_string($stored) || trim($stored) === '') {
            return null;
        }
        $geometries = json_decode($stored);
        if (!is_object($geometries) || !is_array($geometries->features ?? null)) {
            return null;
        }
        $drawable = array_values(array_filter($geometries->features, static fn ($feature) => is_object($feature) && is_object($feature->geometry ?? null)));
        if ($drawable === []) {
            return null;
        }
        $geometries->features = $drawable;

        return $geometries;
    }

    /** @param array<string, mixed> $entry */
    private function markerIcon(array $entry): ?string
    {
        $fromList = $this->itemIcon($entry);
        if ($fromList !== null) {
            return $fromList;
        }
        $parameter = $this->arguments['icon'] ?? null;
        $field = (string)($this->arguments['iconfield'] ?? '');
        $default = (string)$this->getService(RuntimeConfig::class)['baz_marker_icon'];
        $icon = is_array($parameter)
            ? $this->getService(EntryDisplay::class)->customValueFor($parameter, $field, $field === '' ? $entry : $this->shownValues($entry, $field), $default)
            : ((is_string($parameter) && trim($parameter) !== '') ? trim($parameter) : $default);
        $icon = trim((string)($this->arguments['iconprefix'] ?? '') . (string)$icon);
        if ($icon === '') {
            return null;
        }

        return $this->getService(TemplateEngine::class)->legacyIconToSprite($icon)
            ?? '<i class="' . htmlspecialchars($icon, ENT_QUOTES) . '"></i>';
    }

    /**
     * The fields a popup leaves out when the webmaster chose the ones it shows, as the entry view reads them.
     *
     * @param array<mixed>        $forms
     * @param list<string>|string $shown
     */
    private function popupExcludedFields(array $forms, array|string $shown): string
    {
        $shown = array_values(array_filter(array_map('trim', is_array($shown) ? $shown : explode(',', $shown))));
        if ($shown === []) {
            return '';
        }
        $excluded = [];
        foreach ($forms as $form) {
            foreach (is_array($form) ? ($form['prepared'] ?? []) : [] as $field) {
                $name = $field instanceof BazarField ? (string)$field->getPropertyName() : '';
                if ($name !== '' && !in_array($name, $shown, true)) {
                    $excluded[$name] = true;
                }
            }
        }

        return implode(',', array_keys($excluded));
    }

    /**
     * @param array<array<string, mixed>> $entries
     *
     * @return array<string, mixed> what entry-calendar.js needs: the views, how an event opens, and the dates of each entry
     */
    private function calendarSetup(array $entries): array
    {
        $params = $this->arguments;
        $resolver = $this->getService(FieldRoleResolver::class);
        $formManager = $this->getService(FormManager::class);
        $fields = [];
        $events = [];
        foreach ($entries as $entry) {
            $formId = (string)($entry['form_id'] ?? $entry['id_typeannonce'] ?? '');
            if (!isset($fields[$formId])) {
                $form = $formManager->getOne($formId);
                $fields[$formId] = [
                    $resolver->propertyName($form, FieldRole::START_DATE) ?? 'bf_date_debut_evenement',
                    $resolver->propertyName($form, FieldRole::END_DATE) ?? 'bf_date_fin_evenement',
                ];
            }
            [$startField, $endField] = $fields[$formId];
            $start = $entry[$startField] ?? null;
            $recurrence = $entry[$endField . '_data'] ?? null;
            if (!is_string($start) || trim($start) === '' || EntryDateService::isLegacyRecurrenceChild($recurrence)) {
                continue;
            }
            $tag = (string)($entry['tag'] ?? '');
            $events[] = array_filter([
                'tag' => $tag,
                'title' => (string)($entry['title'] ?? $entry['bf_titre'] ?? $tag),
                'start' => $start,
                'end' => is_string($entry[$endField] ?? null) && $entry[$endField] !== '' ? $entry[$endField] : null,
                'recurrence' => is_array($recurrence) && ($recurrence['isRecurrent'] ?? null) === '1' ? $recurrence : null,
                'url' => $this->getService(UrlFormatter::class)->href('', $tag),
                'color' => $this->itemColor($entry),
                'icon' => $this->itemIcon($entry),
            ], static fn ($value) => $value !== null);
        }

        $views = ['week' => 'listWeek', 'month' => 'listMonth', 'year' => 'listYear'];
        $listView = $views[$params['showlist'] ?? 'year'] ?? 'listYear';
        $initial = (string)($params['initialview'] ?? 'dayGridMonth');

        return [
            'events' => $events,
            'listView' => $listView,
            'initialView' => $initial === 'list' ? $listView : (in_array($initial, ['timeGridWeek', 'timeGridDay'], true) ? $initial : 'dayGridMonth'),
            'display' => in_array($params['entrydisplay'] ?? '', ['newtab', 'direct', 'sidebar'], true) ? $params['entrydisplay'] : 'modal',
            'icalUrl' => $this->formatBoolean($params, false, 'showicalbutton') ? $this->icalUrl($entries) : null,
        ];
    }

    /**
     * The feed of what the calendar shows: the whole form, or the listed entries once a search, a facet or several forms narrow it.
     *
     * @param array<array<string, mixed>> $entries
     */
    private function icalUrl(array $entries): string
    {
        $ids = (string)(is_array($this->arguments['id'] ?? null) ? implode(',', $this->arguments['id']) : ($this->arguments['id'] ?? ''));
        $narrowed = str_contains($ids, ',')
            || $this->arguments['keywords'] !== $this->arguments['fixedKeywords']
            || $this->getService(BazarListService::class)->checkedFacets() !== [];
        $query = array_filter([
            'id' => str_contains($ids, ',') ? null : $ids,
            'datefilter' => $this->arguments['datefilter'] ?? null,
            'query' => $narrowed ? 'tag=' . implode(',', array_map(static fn (array $entry): string => (string)($entry['tag'] ?? ''), $entries)) : null,
        ], static fn ($value) => $value !== null && $value !== '');

        return $this->getService(UrlFormatter::class)->href('', 'api/entries/ical', $query, false);
    }

    /**
     * One tableau column descriptor per displayable facet of a field (checkbox options may fan out).
     *
     * @return array<int,array<string,mixed>>
     */
    private function tableauFieldCols(BazarField $field, bool $checkboxFieldsInColumns, bool $displayImagesAsThumbnails): array
    {
        $propertyName = $field->getPropertyName();
        if (empty($propertyName)) {
            return [];
        }

        $fieldLabel = $field->getLabel();
        if ($field instanceof MapField) {
            return [[
                'propertyName' => $propertyName,
                'title' => $fieldLabel,
                'key' => null,
                'mapFieldId' => $propertyName,
                'multivalues' => false,
            ]];
        }
        if ($field instanceof CheckboxField && $checkboxFieldsInColumns) {
            $options = $field->getOptions();
            if (empty($options)) {
                return [];
            }
            $cols = [];
            foreach ($options as $key => $optionName) {
                $cols[] = [
                    'propertyName' => $propertyName,
                    'title' => "$fieldLabel - $optionName",
                    'key' => $key,
                    'mapFieldId' => null,
                    'multivalues' => false,
                ];
            }

            return $cols;
        }

        return [[
            'propertyName' => $propertyName,
            'title' => $fieldLabel,
            'key' => null,
            'mapFieldId' => null,
            'multivalues' => $field instanceof CheckboxField,
            'htmlAsText' => $field instanceof TextareaField && $field->getSyntax() === TextareaField::SYNTAX_HTML,
            'numeric' => ($field instanceof TextField && $field->isNumeric()) || $field instanceof CalcField,
            'decimals' => $field instanceof TextField || $field instanceof CalcField ? $field->getDecimals() : null,
        ] + ($displayImagesAsThumbnails && $field instanceof ImageField ? ['imageAsThumbnail' => true] : [])];
    }

    /**
     * @param array<mixed> $optionsIfDisplayvaluesinsteadofkeys
     * @param array<mixed> $sanitizedParams
     */
    private function tableauCollectOptions(BazarField $field, array &$optionsIfDisplayvaluesinsteadofkeys, array $sanitizedParams): void
    {
        $propertyName = $field->getPropertyName();
        if ($sanitizedParams['displayvaluesinsteadofkeys']
            && $field instanceof EnumField
            && !isset($optionsIfDisplayvaluesinsteadofkeys[$propertyName])) {
            $optionsIfDisplayvaluesinsteadofkeys[$propertyName] = $field->getOptions();
        }
    }

    /** The oldest date a `period=` argument admits, or null when it names no period at all. */
    /** `BAZ_DELTA` is a configuration value, so it arrives as whatever the config file holds. */
    private function configuredDelta(): int
    {
        $delta = $this->params->get('BAZ_DELTA');

        return is_numeric($delta) ? (int)$delta : 12;
    }

    private function formatDateMin(mixed $period): ?string
    {
        switch ($period) {
            case 'day':
                $d = strtotime('-1 day');

                return date('Y-m-d H:i:s', $d);
            case 'week':
                $d = strtotime('-1 week');

                return date('Y-m-d H:i:s', $d);
            case 'month':
                $d = strtotime('-1 month');

                return date('Y-m-d H:i:s', $d);
        }

        return null;
    }
}
