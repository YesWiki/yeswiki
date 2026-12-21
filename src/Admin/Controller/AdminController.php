<?php

namespace YesWiki\Admin\Controller;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use YesWiki\Admin\Api\AdminLogsApiController;
use YesWiki\Admin\Service\Onboarding;
use YesWiki\Content\Service\MenuManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\TemplateFieldCatalog;
use YesWiki\Content\Service\TranslationCoverage;
use YesWiki\Core\DashboardShell;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\Flash;
use YesWiki\Kernel\Service\HealthService;
use YesWiki\Kernel\Service\Journal;
use YesWiki\Kernel\Service\LanguageService;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Component\ComponentRegistry;
use YesWiki\Render\Component\HiddenComponents;
use YesWiki\Render\Service\CustomCssService;
use YesWiki\Render\Service\CustomTemplateService;
use YesWiki\Render\Service\LayoutService;
use YesWiki\Render\Service\PresetService;
use YesWiki\Render\Service\TemplateEngine;
use YesWiki\Render\Service\TemplateOverrides;

/** `/admin/*` -- the wiki's administration, as routes rather than as pages. */
class AdminController extends YesWikiController
{
    use DashboardShell;

    private const ADMIN_ACL = ['@admins'];

    #[Route('/admin', options: ['acl' => self::ADMIN_ACL])]
    public function index(): RedirectResponse
    {
        return new RedirectResponse($this->getService(UrlFormatter::class)->href('', 'admin/content'));
    }

    #[Route('/admin/content', options: ['acl' => self::ADMIN_ACL])]
    public function content(): Response
    {
        return $this->page('@core/admin/content.twig', 'admin/content');
    }

    /** The Journal: what happened, and what broke (ticket 51). */
    #[Route('/admin/logs', options: ['acl' => self::ADMIN_ACL])]
    public function logs(): Response
    {
        $request = $this->getService(CurrentRequest::class)->get();
        $config = $this->getService(RuntimeConfig::class);

        return $this->page('@core/admin/logs.twig', 'admin/logs', [
            'levels' => AdminLogsApiController::levels(),
            'preset' => [
                'action' => trim((string)$request->query->get('action', '')),
                'target' => trim((string)$request->query->get('target', '')),
            ],
            'auditDays' => (int)($config[Journal::AUDIT_PURGE_SETTING] ?? 365),
            'diagnosticDays' => (int)($config[Journal::DIAGNOSTIC_PURGE_SETTING] ?? 14),
        ]);
    }

    /** What is wrong with this wiki right now, re-derived every time it is asked (ticket 52). */
    #[Route('/admin/health', options: ['acl' => self::ADMIN_ACL])]
    public function health(): Response
    {
        return $this->page('@core/admin/health.twig', 'admin/health', [
            'findings' => $this->getService(HealthService::class)->findings(),
        ]);
    }

    #[Route('/admin/keywords', options: ['acl' => self::ADMIN_ACL])]
    public function keywords(): Response
    {
        return $this->page('@core/admin/keywords.twig', 'admin/keywords');
    }

    /** How far every Content has been translated, and one link per Content per language to go and do it. */
    #[Route('/admin/translations', options: ['acl' => self::ADMIN_ACL])]
    public function translations(): Response
    {
        $query = $this->getService(CurrentRequest::class)->get()->query;
        $coverage = $this->getService(TranslationCoverage::class);

        $report = $coverage->report([
            'group' => (string)$query->get('group', ''),
            'language' => (string)$query->get('language', ''),
            'state' => (string)$query->get('state', ''),
            'page' => (int)$query->get('page', 1),
        ]);

        $names = $this->getService(LanguageService::class)->languagesList();

        return $this->page('@core/admin/translations.twig', 'admin/translations', $report + [
            'languageNames' => array_combine(
                $report['languages'],
                array_map(fn (string $code) => (string)($names[$code]['nativeName'] ?? $code), $report['languages'])
            ),
            'sourceName' => (string)($names[$report['source']]['nativeName'] ?? $report['source']),
            'filters' => [
                'group' => (string)$query->get('group', ''),
                'language' => (string)$query->get('language', ''),
                'state' => (string)$query->get('state', ''),
            ],
        ]);
    }

    /** The wiki's chrome: its brand and its two menus (ticket 30). */
    #[Route('/admin/layout', methods: ['GET', 'POST'], options: ['acl' => self::ADMIN_ACL])]
    public function layout(): Response
    {
        $layout = $this->getService(LayoutService::class);
        $request = $this->getService(CurrentRequest::class)->get();

        if ($request->isMethod('POST')) {
            $this->saveLayout($layout, $request);

            return new RedirectResponse($this->getService(UrlFormatter::class)->href('', 'admin/layout'));
        }

        $pageManager = $this->getService(PageManager::class);
        $pages = [];
        foreach (LayoutService::PAGES as $tag) {
            $pages[] = [
                'tag' => $tag,
                'label' => _t('ADMIN_LAYOUT_PAGE_' . strtoupper(substr($tag, 4))),
                'content' => $layout->pageContent($tag),
            ];
        }

        $menus = $this->getService(MenuManager::class);

        return $this->page('@core/admin/layout.twig', 'admin/layout', [
            'title' => $layout->ownTitle(),
            'fallbackTitle' => $layout->title(),
            'logo' => $layout->logo(),
            'brandModes' => LayoutService::BRAND_MODES,
            'brandMode' => $layout->brandMode(),
            'menus' => $menus->readable(),
            'navbarMenu' => $menus->isMenu($layout->navbar()) ? $layout->navbar() : '',
            'navbarRows' => $menus->rowsToEdit($layout->navbar()),
            'navbarFlags' => $layout->navbarFlags(),
            'quickMenu' => $menus->isMenu($layout->quickMenu()) ? $layout->quickMenu() : '',
            'quickMenuRows' => $menus->rowsToEdit($layout->quickMenu()),
            'quickMenuFlags' => $layout->quickMenuFlags(),
            'accountMenu' => $layout->accountMenu(),
            'railMenu' => $layout->railMenu(),
            'accountButton' => $layout->hasAccountButton(),
            'navbarHeight' => $layout->navbarHeight(),
            'navbarHeightMin' => LayoutService::NAVBAR_HEIGHT_MIN,
            'navbarHeightMax' => LayoutService::NAVBAR_HEIGHT_MAX,
            'navbarPositions' => LayoutService::NAVBAR_POSITIONS,
            'navbarPosition' => $layout->wikiNavbarPosition(),
            'headerPositions' => LayoutService::HEADER_POSITIONS,
            'headerPosition' => $layout->headerPosition(),
            'pages' => $pages,
            'configWritable' => $layout->isConfigWritable(),
        ]);
    }

    /** The entries of the menu just chosen for a placement, for the Layout screen to edit in place. */
    #[Route('/admin/layout/menu', methods: ['GET'], options: ['acl' => self::ADMIN_ACL])]
    public function layoutMenu(): Response
    {
        $query = $this->getService(CurrentRequest::class)->get()->query;
        $placement = $query->getString('placement') === 'quick' ? 'quick' : 'navbar';
        $menu = $query->getString($placement . '_menu');

        return new Response($this->render('@core/admin/_layout-menu.twig', [
            'placement' => $placement,
            'menu' => $menu,
            'rows' => $this->getService(MenuManager::class)->rowsToEdit($menu),
        ]));
    }

    /** One of the chrome pages that is still a page, written from the Layout screen. */
    #[Route('/admin/layout/page', methods: ['POST'], options: ['acl' => self::ADMIN_ACL])]
    public function layoutPage(): Response
    {
        $request = $this->getService(CurrentRequest::class)->get();

        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);

            $tag = (string)$request->request->get('tag', '');
            $content = (string)$request->request->get('content_' . $tag, '');
            $this->getService(LayoutService::class)->savePage($tag, $content);

            Flash::success(_t('ADMIN_LAYOUT_SAVED'));
        } catch (\Throwable $failed) {
            Flash::error(_t('ADMIN_LAYOUT_NOT_SAVED') . ' ' . $failed->getMessage());
        }

        return new RedirectResponse($this->getService(UrlFormatter::class)->href('', 'admin/layout'));
    }

    /** The top bar as the form being filled in describes it -- previewed, not saved. */
    #[Route('/admin/layout/preview', methods: ['POST'], options: ['acl' => self::ADMIN_ACL])]
    public function layoutPreview(): Response
    {
        $request = $this->getService(CurrentRequest::class)->get();
        [$brand, $navbar, $quickMenu] = $this->readLayoutForm($request);

        $chrome = $this->getService(LayoutService::class)->fromForm($brand, $navbar, $quickMenu);

        return new Response($this->getService(TemplateEngine::class)->renderLayoutChrome($chrome));
    }

    /**
     * The three structures the Layout form describes, without deciding what to do with them.
     *
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>|null, 2: list<array<string, mixed>>|null}
     */
    private function readLayoutForm(SymfonyRequest $request): array
    {
        $brand = [
            'title' => (string)$request->request->get('layout_title', ''),
            'logo' => (string)$request->request->get('layout_logo', ''),
            'brand' => (string)$request->request->get('layout_brand', 'text'),
            'account' => $request->request->has('layout_account_button'),
            'height' => $request->request->get('layout_navbar_height'),
            'navbarPosition' => (string)$request->request->get('layout_navbar_position', ''),
            'headerPosition' => (string)$request->request->get('layout_header_position', ''),
            'navbarMenu' => $request->request->getString('navbar_menu'),
            'quickMenu' => $request->request->getString('quick_menu'),
            'accountMenu' => $request->request->getString('account_menu'),
            'railMenu' => $request->request->getString('rail_menu'),
            'navbarFlags' => self::flagsPosted($request, 'navbar'),
            'quickMenuFlags' => self::flagsPosted($request, 'quick'),
        ];

        $quickMenu = $brand['quickMenu'] === $brand['navbarMenu'] ? null : self::rowsPosted($request, 'quick');

        return [$brand, self::rowsPosted($request, 'navbar'), $quickMenu];
    }

    /**
     * The entries one placement posted, null when they are not those of the menu it chose.
     *
     * @return list<array<string, mixed>>|null
     */
    private static function rowsPosted(SymfonyRequest $request, string $placement): ?array
    {
        $menu = $request->request->getString($placement . '_menu');

        return $menu === '' || $menu !== $request->request->getString($placement . '_rows_of')
            ? null
            : array_values(array_filter($request->request->all($placement), 'is_array'));
    }

    /**
     * The three display flags one placement posted.
     *
     * Read as "what the form said" rather than "what changed": an unchecked box posts nothing, so
     * only a form that carried the fieldset at all may turn a flag off.
     *
     * @return array<string, bool>|null null when this form does not edit that placement's flags
     */
    private static function flagsPosted(SymfonyRequest $request, string $placement): ?array
    {
        if (!$request->request->has($placement . '_flags') && !$request->request->has($placement . '_flags_present')) {
            return null;
        }
        $posted = $request->request->all($placement . '_flags');

        return [
            'showicons' => !empty($posted['showicons']),
            'showlabels' => !empty($posted['showlabels']),
            'showdropdown' => !empty($posted['showdropdown']),
        ];
    }

    /** Read the whole form back into configuration -- the same reading the preview does. */
    private function saveLayout(LayoutService $layout, SymfonyRequest $request): void
    {
        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);

            [$brand, $navbar, $quickMenu] = $this->readLayoutForm($request);
            $layout->save($brand, $navbar, $quickMenu);

            Flash::success(_t('ADMIN_LAYOUT_SAVED'));
        } catch (TokenNotFoundException $invalidToken) {
            Flash::error(_t('ADMIN_LAYOUT_NOT_SAVED') . ' ' . $invalidToken->getMessage());
        } catch (\Throwable $failed) {
            Flash::error(_t('ADMIN_LAYOUT_NOT_SAVED') . ' ' . $failed->getMessage());
        }
    }

    /** The wiki's colours and type: its presets (ticket 30). */
    #[Route('/admin/preset', methods: ['GET', 'POST'], options: ['acl' => self::ADMIN_ACL])]
    public function preset(): Response
    {
        $presets = $this->getService(PresetService::class);
        $request = $this->getService(CurrentRequest::class)->get();

        if ($request->isMethod('POST')) {
            $this->applyPresetChange($presets, $request);

            return new RedirectResponse($this->getService(UrlFormatter::class)->href('', 'admin/preset'));
        }

        return $this->page('@core/admin/preset.twig', 'admin/preset', [
            'presets' => $presets->all(),
            'tokens' => PresetService::TOKENS,
            'groups' => PresetService::GROUPS,
            'schemes' => PresetService::SCHEMES,
            'swatches' => PresetService::SWATCHES,

            'palette' => PresetService::PALETTE,

            'rows' => PresetService::rowsByGroup(),

            'inkFor' => PresetService::INK_FOR,

            'fontStacks' => PresetService::FONT_STACKS,

            'webfonts' => $presets->webfonts(),

            'googleFontsUrl' => rtrim(
                (string)$this->getService(RuntimeConfig::class)->getValue('base_url'),
                '?'
            ) . 'src/assets/google-fonts.json',
            'defaultPreset' => $presets->default(),

            'defaultValues' => $presets->valuesFor($presets->default()),
            'configWritable' => $presets->isConfigWritable(),
            'presetsWritable' => $presets->arePresetsWritable(),
        ]);
    }

    /** Select, save or delete a preset. */
    private function applyPresetChange(PresetService $presets, SymfonyRequest $request): void
    {
        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);

            switch ($request->request->get('preset_action')) {
                case 'select':
                    $selected = (string)$request->request->get('preset', '');
                    $presets->select($selected);
                    Flash::success($selected === ''
                        ? _t('ADMIN_PRESET_DESELECTED')
                        : _t('ADMIN_PRESET_SELECTED', ['name' => $presets->nameOf($selected)]));
                    break;

                case 'duplicate':
                    $copy = $presets->duplicate((string)$request->request->get('preset', ''));
                    Flash::success(_t('ADMIN_PRESET_DUPLICATED', ['name' => $presets->nameOf($copy)]));
                    break;

                case 'save':
                    $values = ['light' => [], 'dark' => []];
                    $posted = [
                        'light' => (array)$request->request->all('light'),
                        'dark' => (array)$request->request->all('dark'),
                    ];
                    foreach (PresetService::TOKENS as $token => $definition) {
                        $values['light'][$token] = trim((string)($posted['light'][$token] ?? ''));
                        if ($definition['kind'] === PresetService::KIND_COLOR) {
                            $values['dark'][$token] = trim((string)($posted['dark'][$token] ?? ''));
                        }
                    }

                    $saved = $presets->save(
                        (string)$request->request->get('preset', ''),
                        (string)$request->request->get('preset_name', ''),
                        $values
                    );

                    Flash::success(_t('ADMIN_PRESET_SAVED', ['name' => $presets->nameOf($saved)]));
                    break;

                case 'import':
                    $upload = $request->files->get('preset_file');
                    if (!$upload instanceof UploadedFile || !$upload->isValid()) {
                        throw new \InvalidArgumentException(_t('ADMIN_PRESET_IMPORT_NO_FILE'));
                    }
                    if ($upload->getSize() > PresetService::IMPORT_MAX_BYTES || strtolower($upload->getClientOriginalExtension()) !== 'css') {
                        throw new \InvalidArgumentException(_t('ADMIN_PRESET_IMPORT_BAD_FILE'));
                    }
                    $imported = $presets->import($upload->getClientOriginalName(), $upload->getContent());
                    Flash::success(_t('ADMIN_PRESET_IMPORTED', ['name' => $presets->nameOf($imported)]));
                    $fonts = $presets->fontsNotInstalled($imported);
                    if ($fonts !== []) {
                        Flash::warning(_t('ADMIN_PRESET_IMPORT_FONTS_MISSING', ['fonts' => implode(', ', $fonts)]));
                    }
                    break;

                case 'install_font':
                    $wiki = trim((string)$request->request->get('font_source', ''));
                    $family = trim((string)$request->request->get('font_family', ''));
                    if ($wiki !== '') {
                        $families = $presets->installFontsFromWiki($wiki, $family);
                        Flash::success(_t('ADMIN_PRESET_FONT_INSTALLED', [
                            'family' => implode(', ', $families),
                        ]));
                        break;
                    }

                    $result = $presets->installFonts($family);
                    if ($result['failed'] !== []) {
                        Flash::warning(_t('ADMIN_PRESET_FONT_INSTALLED_SOME', [
                            'installed' => $result['installed'] === []
                                ? '—'
                                : implode(', ', $result['installed']),
                            'failed' => implode(', ', $result['failed']),
                        ]));
                        break;
                    }
                    Flash::success(_t('ADMIN_PRESET_FONT_INSTALLED', [
                        'family' => implode(', ', $result['installed']),
                    ]));
                    break;

                case 'delete':
                    $deleted = (string)$request->request->get('preset', '');
                    $presets->delete($deleted);
                    Flash::success(_t('ADMIN_PRESET_DELETED', ['name' => $presets->nameOf($deleted)]));
                    break;
            }
        } catch (TokenNotFoundException $invalidToken) {
            Flash::error(_t('ADMIN_PRESET_NOT_SAVED') . ' ' . $invalidToken->getMessage());
        } catch (\Throwable $failed) {
            Flash::error(_t('ADMIN_PRESET_NOT_SAVED') . ' ' . $failed->getMessage());
        }
    }

    /** Which components the palette offers, for everyone. */
    #[Route('/admin/components', methods: ['GET', 'POST'], options: ['acl' => self::ADMIN_ACL])]
    public function components(): Response
    {
        $registry = $this->getService(ComponentRegistry::class);
        $hidden = $this->getService(HiddenComponents::class);
        $request = $this->getService(CurrentRequest::class)->get();

        $categories = [];
        foreach ($registry->palette(true) as $group) {
            foreach ($group['components'] as $component) {
                $categories[(string)$component['id']] = (string)$group['id'];
            }
        }

        if ($request->isMethod('POST')) {
            try {
                $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
                $preset = (string)$request->request->get('preset', '');
                $shown = array_map('strval', (array)($request->request->all()['shown'] ?? []));
                $hidden->store(match ($preset) {
                    'minimal' => HiddenComponents::minimal($categories),
                    'all' => [],
                    default => array_values(array_diff(array_keys($categories), $shown)),
                });
                Flash::success(_t('ADMIN_COMPONENTS_SAVED'));
            } catch (TokenNotFoundException $invalidToken) {
                Flash::error(_t('ADMIN_COMPONENTS_NOT_SAVED') . ' ' . $invalidToken->getMessage());
            }

            return new RedirectResponse($this->getService(UrlFormatter::class)->href('', 'admin/components'));
        }

        $groups = [];
        foreach ($registry->palette(true) as $group) {
            if ($group['id'] === Category::Lists->value) {
                $group['label'] = _t('ACTION_BUILDER_CONTENT_LIST');
                $group['families'] = $registry->gallery(true);
            }
            $groups[] = $group;
        }

        return $this->page('@core/admin/components.twig', 'admin/components', [
            'groups' => $groups,
            'hidden' => $hidden->ids(),
        ]);
    }

    /** The wiki's own stylesheet (ticket 30). */
    #[Route('/admin/custom-css', methods: ['GET', 'POST'], options: ['acl' => self::ADMIN_ACL])]
    public function customCss(): Response
    {
        $service = $this->getService(CustomCssService::class);
        $request = $this->getService(CurrentRequest::class)->get();
        $css = $service->read();

        if ($request->isMethod('POST')) {
            try {
                $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);

                $css = str_replace(["\r\n", "\r"], "\n", (string)$request->request->get('custom_css', ''));
                $service->write($css);
                Flash::success(_t('ADMIN_CUSTOM_CSS_SAVED'));
            } catch (TokenNotFoundException $invalidToken) {
                Flash::error(_t('ADMIN_CUSTOM_CSS_NOT_SAVED') . ' ' . $invalidToken->getMessage());
            } catch (\Throwable $failed) {
                Flash::error(_t('ADMIN_CUSTOM_CSS_NOT_SAVED') . ' ' . $failed->getMessage());
            }
        }

        return $this->page('@core/admin/custom-css.twig', 'admin/custom-css', [
            'css' => $css,
            'path' => $service->path(),
            'writable' => $service->isWritable(),
        ]);
    }

    /** The outgoing webhooks tied to no one form, the bot they post as, and a list of those set on forms. */
    #[Route('/admin/webhooks', methods: ['GET', 'POST'], options: ['acl' => self::ADMIN_ACL])]
    public function webhooks(): Response
    {
        $webhooks = $this->getService(WebhooksController::class);
        $request = $this->getService(CurrentRequest::class)->get();
        $rows = null;
        $bot = null;

        if ($request->isMethod('POST')) {
            try {
                $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);

                $formats = array_values((array)($request->request->all()['webhook_format'] ?? []));
                $scopes = array_values((array)($request->request->all()['webhook_scope'] ?? []));
                $rows = [];
                foreach (array_values((array)($request->request->all()['webhook_url'] ?? [])) as $i => $url) {
                    $rows[] = ['format' => (string)($formats[$i] ?? ''), 'scope' => (string)($scopes[$i] ?? ''), 'url' => trim((string)$url)];
                }
                $bot = ['name' => trim((string)$request->request->get('webhook_bot_name', '')), 'icon' => trim((string)$request->request->get('webhook_bot_icon', ''))];

                $error = $webhooks->globalWebhookError($rows) ?? $webhooks->formBotError($bot['icon']);
                if ($error === null) {
                    $webhooks->saveGlobalWebhooks($rows);
                    $webhooks->saveFormBot(0, $bot['name'], $bot['icon']);
                    Flash::success(_t('ADMIN_WEBHOOKS_SAVED'));
                    $rows = null;
                    $bot = null;
                } else {
                    Flash::error($error);
                }
            } catch (TokenNotFoundException $invalidToken) {
                Flash::error(_t('ADMIN_WEBHOOKS_NOT_SAVED') . ' ' . $invalidToken->getMessage());
            }
        }

        return $this->page('@core/admin/webhooks.twig', 'admin/webhooks', [
            'webhooks' => array_values(array_filter($rows ?? $webhooks->globalWebhooks(), fn (array $row): bool => $row['url'] !== '')),
            'formats' => $webhooks->formats(),
            'bot' => $bot ?? $webhooks->formBot(0),
            'defaultBot' => $webhooks->defaultBot(),
            'formWebhooks' => $webhooks->formWebhooksOverview(),
        ]);
    }

    /** The templates this instance overrides (ticket 30). */
    #[Route('/admin/custom-templates', methods: ['GET', 'POST'], options: ['acl' => self::ADMIN_ACL])]
    public function customTemplates(): Response
    {
        $service = $this->getService(CustomTemplateService::class);
        $request = $this->getService(CurrentRequest::class)->get();

        if ($request->isMethod('POST')) {
            $editing = $this->applyCustomTemplateChange($service, $request);

            return new RedirectResponse($this->getService(UrlFormatter::class)->href(
                '',
                'admin/custom-templates' . ($editing === '' ? '' : '&file=' . rawurlencode($editing))
            ));
        }

        $editing = (string)$request->query->get('file', '');
        $contents = '';
        $shipped = null;
        if ($editing !== '' && $service->exists($editing)) {
            $contents = $service->read($editing);
            $shipped = $service->readShipped($editing);
        } else {
            $editing = '';
        }

        return $this->page(CustomTemplateService::SCREEN_TEMPLATE, 'admin/custom-templates', [
            'overrides' => $service->overrides(),
            'shippedTemplates' => $service->shipped(),
            'directory' => CustomTemplateService::DIRECTORY,
            'writable' => $service->isWritable(),
            'editing' => $editing,
            'editingInDatabase' => $editing !== '' && $service->inTheDatabase($editing),
            'editingOnDisk' => $editing !== '' && $service->isOnDisk($editing),
            'editingTag' => $editing === '' ? '' : TemplateOverrides::tagFor($editing),
            'contents' => $contents,
            'fieldCatalog' => $editing === '' ? null : $this->getService(TemplateFieldCatalog::class)->forTemplate($editing, $contents),

            'original' => $shipped,
        ]);
    }

    /** Save, revert, or start an override -- three buttons on one form. */
    private function applyCustomTemplateChange(CustomTemplateService $service, SymfonyRequest $request): string
    {
        $file = (string)$request->request->get('file', '');

        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);

            if ($request->request->has('revert')) {
                $service->delete($file);
                Flash::success(_t('ADMIN_TEMPLATES_REVERTED', ['name' => $file]));

                return '';
            }

            if ($request->request->has('create')) {
                $file = $service->copyFromShipped((string)$request->request->get('shipped', ''));
                Flash::success(_t('ADMIN_TEMPLATES_CREATED', ['name' => $file]));

                return $file;
            }

            $service->write($file, str_replace(["\r\n", "\r"], "\n", (string)$request->request->get('contents', '')));
            Flash::success(_t('ADMIN_TEMPLATES_SAVED', ['name' => $file]));
        } catch (TokenNotFoundException $invalidToken) {
            Flash::error(_t('ADMIN_TEMPLATES_NOT_SAVED') . ' ' . $invalidToken->getMessage());
        } catch (\Throwable $failed) {
            Flash::error(_t('ADMIN_TEMPLATES_NOT_SAVED') . ' ' . $failed->getMessage());
        }

        return $file;
    }

    #[Route('/admin/files', options: ['acl' => self::ADMIN_ACL])]
    public function files(): Response
    {
        return $this->page('@core/admin/files.twig', 'admin/files');
    }

    #[Route('/admin/users', options: ['acl' => self::ADMIN_ACL])]
    public function users(): Response
    {
        return $this->page('@core/admin/users.twig', 'admin/users');
    }

    #[Route('/admin/groups', options: ['acl' => self::ADMIN_ACL])]
    public function groups(): Response
    {
        return $this->page('@core/admin/groups.twig', 'admin/groups');
    }

    /** The onboarding screen's form: the Starters it names, or none for an empty wiki. */
    #[Route('/admin/onboarding', methods: ['POST'], options: ['acl' => self::ADMIN_ACL])]
    public function onboarding(): RedirectResponse
    {
        $request = $this->getService(CurrentRequest::class)->get();
        $onboarding = $this->getService(Onboarding::class);

        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
            if ($onboarding->isPending()) {
                $chosen = $request->request->all()['starters'] ?? [];
                $onboarding->apply(
                    $request->request->get('empty') ? [] : array_values(array_filter((array)$chosen, 'is_string')),
                    $request->request->get('activitypub') === '1'
                );
            }
        } catch (\Throwable $failed) {
            Flash::error(_t('ONBOARDING_FAILED') . ' ' . $failed->getMessage());
        }

        return new RedirectResponse($this->getService(UrlFormatter::class)->href('', $onboarding->rootPage()));
    }

    /** Who may run each action and each handler; menus and pages may still link to the longer addresses. */
    #[Route('/admin/rights', options: ['acl' => self::ADMIN_ACL])]
    #[Route('/admin/rights/actions', options: ['acl' => self::ADMIN_ACL])]
    #[Route('/admin/rights/handlers', options: ['acl' => self::ADMIN_ACL])]
    public function rights(): Response
    {
        return $this->page('@core/admin/rights.twig', 'admin/rights');
    }

    #[Route('/admin/reactions', options: ['acl' => self::ADMIN_ACL])]
    public function reactions(): Response
    {
        return $this->page('@core/admin/reactions.twig', 'admin/reactions');
    }

    #[Route('/admin/spam', options: ['acl' => self::ADMIN_ACL])]
    public function spam(): Response
    {
        return $this->page('@core/admin/spam.twig', 'admin/spam');
    }

    #[Route('/admin/config', options: ['acl' => self::ADMIN_ACL])]
    public function config(): Response
    {
        return $this->page('@core/admin/config.twig', 'admin/config');
    }

    #[Route('/admin/updates', options: ['acl' => self::ADMIN_ACL])]
    public function updates(): Response
    {
        return $this->page('@core/admin/updates.twig', 'admin/updates');
    }

    #[Route('/admin/backups', options: ['acl' => self::ADMIN_ACL])]
    public function backups(): Response
    {
        return $this->page('@core/admin/backups.twig', 'admin/backups');
    }

    /**
     * @see DashboardController::page() -- same shell, same two shell variables.
     *
     * @param array<string, mixed> $data
     */
    private function page(string $template, string $current, array $data = []): Response
    {
        $this->getService(PageContext::class)->setTag($current);

        $templateEngine = $this->getService(TemplateEngine::class);

        return new Response($templateEngine->renderPage($templateEngine->render($template, $this->dashboardShell($current, $data))));
    }
}
