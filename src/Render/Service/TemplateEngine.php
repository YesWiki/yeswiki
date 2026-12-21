<?php

namespace YesWiki\Render\Service;

use Carbon\Carbon;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use YesWiki\Content\Service\EntryDisplay;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\ListManager;
use YesWiki\Files\Exception\StorageException;
use YesWiki\Files\Service\AttachedFilePaths;
use YesWiki\Files\Service\ImageResizer;
use YesWiki\Files\Service\RemoteImageCache;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\RequestGuard;
use YesWiki\Kernel\Exception\TemplateNotFound;
use YesWiki\Kernel\Service\AssetRegistry;
use YesWiki\Kernel\Service\DateService;
use YesWiki\Kernel\Service\FlashMessageService;
use YesWiki\Kernel\Service\HealthService;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\LanguageService;
use YesWiki\Kernel\Service\NumberDisplay;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\SignedTokens;
use YesWiki\Kernel\Service\StringUtilService;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Kernel\Service\WikiUrls;
use YesWiki\Render\Entity\LayoutChrome;
use YesWiki\Render\Twig\TemplateOverrideLoader;
use YesWiki\Render\Twig\WikiActionLoader;
use YesWiki\Render\Twig\WikiActionSyntax;

class TemplateEngine
{
    protected ContainerInterface $container;
    protected \Twig\Loader\FilesystemLoader $twigLoader;
    private WikiActionLoader $wikiActionLoader;
    private TemplateOverrideLoader $loader;
    protected \Twig\Environment $twig;
    protected AssetRegistry $assetRegistry;
    protected CsrfTokenManager $csrfTokenManager;

    protected UrlFormatter $urlFormatter;

    public function __construct(
        ContainerInterface $container,
        ParameterBagInterface $config,
        AssetRegistry $assetRegistry,
        CsrfTokenManager $csrfTokenManager,
        UrlFormatter $urlFormatter,
        private readonly TwigSearchPath $searchPath,
        private readonly Storage $storage,
    ) {
        $this->urlFormatter = $urlFormatter;
        $this->container = $container;
        $this->assetRegistry = $assetRegistry;
        $this->csrfTokenManager = $csrfTokenManager;

        $this->twigLoader = new \Twig\Loader\FilesystemLoader(['./', YESWIKI_PROGRAM_DIR]);

        if ($this->searchPath->exists('custom/templates/')) {
            $this->twigLoader->addPath('custom/templates/', 'custom');
        }

        foreach ($this->container->get(\YesWiki\Kernel\Service\ExtensionRegistry::class)->all() as $extensionName => $pluginInfo) {
            $paths = ["custom/templates/$extensionName/"];

            $paths[] = "custom/themes/tools/$extensionName/templates/";

            $paths[] = 'custom/templates/' . $extensionName . '/templates/';

            $paths[] = "custom/extensions/$extensionName/templates";

            $paths[] = YESWIKI_PROGRAM_DIR . '/templates/' . $extensionName . '/templates/';
            $paths[] = YESWIKI_PROGRAM_DIR . '/templates/' . $extensionName . '/';

            $paths[] = YESWIKI_PROGRAM_DIR . '/themes/tools/' . $extensionName . '/templates/';
            $paths[] = YESWIKI_PROGRAM_DIR . '/themes/tools/' . $extensionName . '/';

            $favoriteTheme = $config->get('favorite_theme');
            $vFavoriteTheme = is_string($favoriteTheme) ? $favoriteTheme : '';

            $paths[] = YESWIKI_PROGRAM_DIR . "/themes/{$vFavoriteTheme}/tools/" . $extensionName . '/templates/';
            $paths[] = YESWIKI_PROGRAM_DIR . "/themes/{$vFavoriteTheme}/tools/" . $extensionName . '/';

            foreach ($this->container->get(\YesWiki\Kernel\Service\ExtensionRegistry::class)->all() as $otherExtensionName => $otherExtensionPath) {
                $paths[] = "custom/extensions/$otherExtensionName/templates/$extensionName/";
                $paths[] = $otherExtensionPath . "templates/$extensionName/";
            }

            $paths[] = YESWIKI_PROGRAM_DIR . "/extensions/$extensionName/templates/";

            $paths[] = YESWIKI_PROGRAM_DIR . "/extensions/$extensionName/presentation/templates/";

            foreach ($this->searchPath->existing($paths) as $path) {
                $this->twigLoader->addPath($path, $extensionName);
            }
        }

        $corePaths = [];
        $corePaths[] = 'custom/templates/core/';

        foreach ($this->container->get(\YesWiki\Kernel\Service\ExtensionRegistry::class)->all() as $otherExtensionName => $otherExtensionPath) {
            $corePaths[] = $otherExtensionPath . 'templates/core/';
        }
        $corePaths[] = YESWIKI_PROGRAM_DIR . '/templates/';
        foreach ($this->searchPath->existing($corePaths) as $path) {
            $this->twigLoader->addPath($path, 'core');
        }

        $this->twigLoader->addPath(YESWIKI_PROGRAM_DIR . '/templates/', 'shipped');

        $this->loader = new TemplateOverrideLoader(fn (): TemplateOverrides => $this->container->get(TemplateOverrides::class), $this->twigLoader);
        $this->wikiActionLoader = new WikiActionLoader(
            $this->loader,
            fn (string $markdown): string => $this->container->get(MarkdownFormatterService::class)->format($markdown)
        );
        $this->twig = new \Twig\Environment($this->wikiActionLoader, [
            'cache' => 'cache/templates/',
            'auto_reload' => true,
        ]);

        $wikiRequest = $this->container->get(\YesWiki\Kernel\Service\CurrentRequest::class)->get();
        $this->twig->addGlobal('request', [
            'get' => $wikiRequest->query->all(),
            'post' => $wikiRequest->request->all(),
            'request' => array_merge($wikiRequest->query->all(), $wikiRequest->request->all()),
        ]);
        $this->twig->addGlobal('app', [
            'server' => $wikiRequest->server->all(),
            'session' => $_SESSION ?? [],
        ]);
        $this->twig->addGlobal('user', new class($this->container) {
            public function __construct(private readonly ContainerInterface $container)
            {
            }

            public function getName(): string
            {
                return $this->container->get(\YesWiki\Identity\Service\AuthenticationService::class)->signedInName();
            }
        });
        $this->twig->addGlobal('config', $this->container->get(RuntimeConfig::class)->all());
        $this->twig->addGlobal('isInIframe', WikiUrls::iframeSuffixFor());

        $this->addTwigFilters();
        $this->addTwigHelper('dump', function ($var) {
            if (!empty($this->container->get(RuntimeConfig::class)['debug'])) {
                return dump($var);
            }

            return '';
        });
        $this->addTwigHelper('int', function ($content) {
            return (int)$content;
        });
        $this->addTwigHelper('_t', function ($key, $params = []) {
            return self::translateDecoded((string)$key, (array)$params);
        });

        $this->addTwigHelper('b64', function ($pValue) {
            return base64_encode((string)$pValue);
        });

        $this->addTwigHelper('url', function ($options) {
            $options = array_merge(['tag' => '', 'handler' => '', 'params' => []], $options);
            if (substr($options['tag'], 0, 4) === 'api/') {
                $iframe = '';
            } else {
                $iframe = !empty($options['handler']) ? $options['handler'] : WikiUrls::iframeSuffixFor();
            }

            return $this->urlFormatter->href($iframe, $options['tag'], $options['params'], false);
        });
        $this->addTwigHelper('url_with', function ($params) {
            return $this->urlFormatter->currentWith(is_array($params) ? $params : []);
        });
        $this->addTwigHelper('format', function ($text, $formatter = 'wakka') {
            return $this->container->get(MarkdownFormatterService::class)->format($text, $formatter);
        });
        $this->addTwigHelper('include_javascript', function ($file, $first = false, $module = false) {
            $this->assetRegistry->addJsFile($file, $first, $module);
        });

        $this->addTwigHelper('declared_assets', function () {
            return $this->assetRegistry->drain()->toHtml();
        });

        $this->addTwigHelper('page_state', function () {
            $coreAssets = $this->container->get(CoreAssets::class);
            $flash = $this->container->get(FlashMessageService::class)->getMessage();

            return '<script>' . $coreAssets->pageStateScript() . '</script>'
                . ($flash === '' || $flash === null
                    ? ''
                    : '<div class="yw-flash" hidden data-yw-flash="' . htmlspecialchars((string)$flash, ENT_QUOTES) . '"></div>');
        });
        $this->addTwigHelper('include_css', function ($file) {
            $this->assetRegistry->addCssFile($file);
        });
        $this->addTwigHelper('csrfToken', function ($tokenId) {
            if (is_string($tokenId)) {
                return $this->csrfTokenManager->getToken($tokenId)->getValue();
            } elseif (is_array($tokenId)) {
                if (!isset($tokenId['id'])) {
                    throw new \Exception('When array, `$tokenId` should contain `id` key !');
                }
                if (isset($tokenId['refresh']) && $tokenId['refresh'] === true) {
                    return $this->csrfTokenManager->refreshToken($tokenId['id'])->getValue();
                }

                return $this->csrfTokenManager->getToken($tokenId['id'])->getValue();
            }
            throw new \Exception('`$tokenId` should be a string or an array !');
        });
        $this->addTwigHelper('signedToken', function ($tokenId) {
            return $this->container->get(SignedTokens::class)->sign((string)$tokenId);
        });
        $this->addTwigHelper('signedUrl', function ($url) {
            return $this->container->get(RequestGuard::class)->sign((string)$url);
        });
        $this->addTwigHelper('image_at', function ($url, $width = 0, $height = null) {
            $url = (string)$url;
            $width = (int)$width;
            $height = (int)($height ?: $width);
            if ($url === '') {
                return $url;
            }

            $base = $this->urlFormatter->getBaseUrl();
            if (str_starts_with($url, $base) || !preg_match('#^https?://#i', $url)) {
                if ($width < 1 || preg_match('#api/files/[^/?&]+/download#', $url) !== 1) {
                    return $url;
                }

                return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query([
                    'width' => $width,
                    'height' => $height,
                ]);
            }

            return $this->container->get(RemoteImageCache::class)->localUrl(
                $url,
                $width > 0 ? $width : null,
                $height > 0 ? $height : null
            );
        });
        $this->addTwigHelper('image_shape', function ($url): string {
            static $shapes = [];
            $url = (string)$url;
            if (isset($shapes[$url])) {
                return $shapes[$url];
            }
            $base = $this->urlFormatter->getBaseUrl() . '/';
            $local = str_starts_with($url, $base) || preg_match('#^(https?:)?//#i', $url) !== 1;
            if (preg_match('#api/files/([^/?&]+)/download#', $url, $file) === 1) {
                $path = $local ? (string)$this->container->get(FileManager::class)->getPhysicalPath(rawurldecode($file[1])) : '';
            } else {
                $path = $local ? (string)strtok(str_starts_with($url, $base) ? substr($url, strlen($base)) : $url, '?') : '';
            }
            try {
                $size = $path !== '' && $this->storage->exists($path) ? $this->storage->imageSize($path) : false;
            } catch (StorageException) {
                $size = false;
            }
            $ratio = is_array($size) && $size[1] > 0 ? $size[0] / $size[1] : 1.5;

            return $shapes[$url] = $ratio >= 1.15 ? 'landscape' : ($ratio <= 0.87 ? 'portrait' : 'square');
        });
        $this->addTwigHelper('urlImage', function ($options) {
            if (!isset($options['fileName'])) {
                throw new \Exception('`urlImage` should be called with `fileName` key in params!');
            }
            if (!isset($options['width'])) {
                throw new \Exception('`urlImage` should be called with `width` key in params!');
            }
            if (!isset($options['height'])) {
                throw new \Exception('`urlImage` should be called with `height` key in params!');
            }
            $options = array_merge(['mode' => 'fit', 'refresh' => false], $options);
            if (RemoteImageCache::isRemote($options['fileName'])) {
                return $this->container->get(RemoteImageCache::class)->localUrl(
                    $options['fileName'],
                    (int)$options['width'] ?: null,
                    (int)$options['height'] ?: null
                );
            }

            $basePath = $this->urlFormatter->getBaseUrl() . '/';
            $resizer = $this->container->get(ImageResizer::class);
            $image_dest = $resizer->resizedFilename($options['fileName'], (string)$options['width'], (string)$options['height'], $options['mode']);
            $safeRefresh = !$this->container->get(HibernationService::class)->isWikiHibernated()
                && $this->storage->fileExists($image_dest)
                && filter_var($options['refresh'], FILTER_VALIDATE_BOOL)
                && $this->container->get(AclService::class)->isAdmin();
            if (!$this->storage->fileExists($image_dest) || $safeRefresh) {
                $result = $resizer->resize($options['fileName'], $image_dest, $options['width'], $options['height'], $options['mode']);
                if ($result != $image_dest) {
                    return $basePath . $options['fileName'];
                }

                return $basePath . $image_dest;
            }

            return $basePath . $image_dest;
        });
        $this->addTwigHelper('hasAcl', function ($acl, $tag = '', $adminCheck = true) {
            return $this->container->get(AclService::class)->check($acl, null, $adminCheck, $tag);
        });
        $this->addTwigHelper('renderAction', function ($name, $params = []) {
            return $this->container->get(ActionRunner::class)->run($name, $params);
        });
        $this->addTwigHelper('optionalAction', function ($name) {
            return $this->container->get(ActionRunner::class)->runIfExists($name);
        });
        $this->addTwigHelper('closeAction', function ($name) {
            return $this->container->get(ActionRunner::class)->close($name);
        });

        $this->addTwigHelper('action', function ($actionString) {
            return $this->container->get(ActionRunner::class)->action($actionString);
        });

        $this->addTwigHelper('brand_logo', fn (): string => $this->brandLogoUrl());
        $this->addTwigHelper('brand_title', fn (): string => $this->container->get(LayoutService::class)->current()->title);

        $this->twig->addFunction(new \Twig\TwigFunction('iconFromLegacy', function ($classString, $extraClass = '') {
            return $this->legacyIconToSprite(is_string($classString) ? $classString : null, $extraClass);
        }, ['is_safe' => ['html']]));

        $this->twig->addFunction(new \Twig\TwigFunction('entryField', function ($entry, $name) {
            if (!is_array($entry) || !is_string($name) || $name === '') {
                return '';
            }
            $field = $this->container->get(FormManager::class)->findFieldFromNameOrPropertyName($name, (string)($entry['form_id'] ?? $entry['id_typeannonce'] ?? ''));

            return $field === null ? '' : (string)$field->renderStaticIfPermitted($entry);
        }, ['is_safe' => ['html']]));

        $this->twig->addFunction(new \Twig\TwigFunction('nodeIcon', function ($source, $value) {
            return $this->renderNodeIcon((string)$source, (string)$value) ?? '';
        }, ['is_safe' => ['html']]));
        $this->twig->addFunction(new \Twig\TwigFunction('icon', function ($name, $extraClass = '') {
            $class = trim('yw-icon ' . $extraClass);

            return '<svg class="' . htmlspecialchars($class, ENT_QUOTES) . '" aria-hidden="true"><use href="' . htmlspecialchars($this->spriteUrl(), ENT_QUOTES) . '#' . htmlspecialchars($name, ENT_QUOTES) . '"/></svg>';
        }, ['is_safe' => ['html']]));
        $this->addTwigHelper('addJavascript', function ($js) {
            $this->assetRegistry->addJs((string)$js);

            return '';
        });
        $this->addTwigHelper('reaction', function ($entry, $reactionId) {
            $form = $this->container->get(FormManager::class)->getOne($entry['form_id']);
            $found = false;
            foreach ($form['prepared'] as $i => $element) {
                if ($reactionId == $element->getPropertyName()) {
                    $found = $i;
                }
            }
            if ($found) {
                return $form['prepared'][$found]->renderStaticIfPermitted($entry);
            }
        });

        $this->addTwigHelper('customValueForEntry', function ($parameter, $field, $entry, $default = '') {
            return $this->container->get(EntryDisplay::class)->customValueFor($parameter, $field, $entry, $default);
        });

        $this->addTwigHelper('entryColor', function ($field, $entry, $default = '') {
            return $this->container->get(EntryDisplay::class)->colorForEntry($field, $entry, $default);
        });
        $this->addTwigHelper('entryIcon', function ($field, $entry, $default = '') {
            return $this->container->get(EntryDisplay::class)->iconForEntry($field, $entry, $default);
        });

        $this->addTwigHelper('hasAccess', function ($privilege, $tag = '') {
            return $this->container->get(AclService::class)->hasAccess($privilege, $tag ?: '');
        });
        $this->addTwigHelper('userIsAdmin', function () {
            return (bool)$this->container->get(AclService::class)->isAdmin();
        });
        $this->addTwigHelper('userIsOwner', function ($tag = '') {
            return $this->container->get(AclService::class)->isOwner($tag ?: '');
        });
        $this->addTwigHelper('absoluteUrl', function () {
            return WikiUrls::absoluteUrl();
        });

        $this->addTwigHelper('renderEntry', function ($showManagementBar, $entry, $form = '') {
            return $this->container->get(EntryDisplay::class)->renderEntry($showManagementBar, $entry, $form ?: '');
        });

        $this->addTwigHelper('resizedImage', function ($image, $width, $height, $mode = 'crop', $separator = 'x') {
            if (RemoteImageCache::isRemote($image)) {
                return $this->container->get(RemoteImageCache::class)->localUrl($image, (int)$width ?: null, (int)$height ?: null);
            }

            return $this->container->get(ImageResizer::class)->cached('files/' . $image, $width, $height, $mode);
        });

        $this->addTwigHelper('resizeImageTo', function ($source, $destination, $width, $height, $mode = 'fit') {
            return $this->container->get(ImageResizer::class)->cached($source, $width, $height, $mode);
        });

        $this->addTwigHelper('timestamp', function ($value) {
            return (int)strtotime((string)$value);
        });
        $this->addTwigHelper('removeAccents', function ($text) {
            return StringUtilService::withoutDiacritics((string)$text);
        });
        $this->addTwigHelper('fileExists', function ($path) {
            return $this->storage->exists((string)$path);
        });

        $this->addTwigHelper('qrCode', function ($content, $prefix = 'qrcode') {
            $cacheImage = 'cache/' . preg_replace('/[^\w-]/', '', (string)$prefix) . '-' . md5((string)$content) . '.svg';
            if (!$this->storage->exists($cacheImage) || (!empty($_GET['refresh']) && $_GET['refresh'] == '1')) {
                $this->container->get(\YesWiki\Content\Service\QrCodeService::class)->generateToFile($content, $cacheImage);
            }

            return $cacheImage;
        });
        $this->addTwigHelper('listValues', function ($listId, $parent = null) {
            return $this->container->get(ListManager::class)->getOne($listId, $parent);
        });
        $this->addTwigHelper('fileUrl', function ($fileName) {
            if (RemoteImageCache::isRemote($fileName)) {
                return $fileName;
            }

            return $this->container->get(Storage::class)->url(AttachedFilePaths::UPLOAD_DIR . $fileName);
        });

        $this->addTwigHelper('layout_chrome', fn () => $this->renderLayoutChrome());

        $this->addTwigHelper('layout_root_style', fn () => $this->layoutRootStyle());

        $this->addTwigHelper('layout_edit', fn (string $part) => $this->renderChromeEditLink($part));

        $this->addTwigHelper(
            'layout_page',
            fn (string $role) => $this->container->get(LayoutService::class)->pageFor($role)
        );

        $this->addTwigHelper('account_links', fn () => $this->container->get(MenuRenderer::class)->links($this->container->get(LayoutService::class)->accountMenu()));

        $this->addTwigHelper('rail_links', fn () => $this->container->get(MenuRenderer::class)->links($this->container->get(LayoutService::class)->railMenu()));

        $this->addTwigHelper('layout_position', fn (string $part) => $this->layoutPosition($part));

        $this->addTwigHelper('layout_tools', fn () => $this->renderViewerTools());
    }

    /** The whole top bar: the menu toggle, the brand, the navbar and the quick menu. */
    public function renderLayoutChrome(?LayoutChrome $chrome = null): string
    {
        $chrome ??= $this->container->get(LayoutService::class)->current();

        return $this->render('@core/layout/chrome.twig', [
            'brand' => $this->renderLayout('brand', $chrome),
            'navbar' => $this->renderLayout('navbar', $chrome),
            'quickMenu' => $this->renderLayout('quick-menu', $chrome),
            'editChrome' => $this->renderChromeEditLink('navbar'),
        ]);
    }

    /** The viewer's own controls, docked in a corner of their own: Colour scheme, and language. */
    private function renderViewerTools(): string
    {
        return $this->render('@core/layout/tools.twig', [
            'languages' => $this->container->get(LanguageSwitch::class)->options(),
            'language' => $this->container->get(LanguageService::class)->preferredLanguage(),
        ]);
    }

    /** Where a squelette puts one of the two movable parts: the main menu, and the banner. */
    private function layoutPosition(string $part): string
    {
        $layout = $this->container->get(LayoutService::class);

        return $part === 'header' ? $layout->headerPosition() : $layout->navbarPosition();
    }

    /** The `style` attribute the document's root element wears. */
    public function layoutRootStyle(?LayoutChrome $chrome = null): string
    {
        $chrome ??= $this->container->get(LayoutService::class)->current();

        return '--yw-navbar-height: ' . $chrome->navbarHeight . 'px';
    }

    /** The layout's logo as a URL, '' when it has none. */
    public function brandLogoUrl(?LayoutChrome $chrome = null): string
    {
        $logo = ($chrome ?? $this->container->get(LayoutService::class)->current())->logo;

        return ($logo === '' || preg_match('~^([a-z][a-z0-9+.-]*:|//|/)~i', $logo) === 1)
            ? $logo
            : $this->container->get(Storage::class)->url($logo);
    }

    /** One of the three chrome parts, rendered from a LayoutChrome. */
    private function renderLayout(string $part, LayoutChrome $chrome): string
    {
        $current = $this->container->get(\YesWiki\Kernel\Service\PageContext::class)->getTag();

        if ($part === 'brand') {
            return $this->render('@core/layout/brand.twig', [
                'mode' => $chrome->brandMode,
                'title' => $chrome->title,
                'logo' => $this->brandLogoUrl($chrome),

                'home' => $this->urlFormatter->href('', (string)$this->container->get(RuntimeConfig::class)['root_page'], null, false),
            ]);
        }

        if ($part === 'navbar') {
            return $this->container->get(MenuRenderer::class)->renderNodes(
                $chrome->navbar,
                MenuRenderer::NAVBAR,
                $chrome->navbarFlags
            );
        }

        $appended = ($chrome->accountButton ? $this->container->get(Performer::class)->run('login', 'action', []) : '')
            . $this->renderHealthBadge();

        return $this->container->get(MenuRenderer::class)->renderNodes(
            $chrome->quickMenu,
            MenuRenderer::QUICK,
            $chrome->quickMenuFlags + ['appended' => $appended]
        );
    }

    /** What is broken, when there is something and the viewer can do something about it (ticket 52). */
    private function renderHealthBadge(): string
    {
        if (!$this->container->get(AclService::class)->isAdmin()) {
            return '';
        }

        $count = $this->container->get(HealthService::class)->brokenCount();
        if ($count === 0) {
            return '';
        }

        return $this->render('@core/layout/health-badge.twig', [
            'href' => $this->urlFormatter->href('', 'admin/health', null, false),
            'label' => _t('ADMIN_HEALTH_BADGE', ['count' => $count]),
            'count' => $count,
        ]);
    }

    /** The pencil that opens the screen or page behind a piece of chrome. */
    private function renderChromeEditLink(string $part): string
    {
        if (!$this->container->get(AclService::class)->isAdmin()) {
            return '';
        }

        if ($part === 'navbar') {
            return $this->render('@core/layout/edit-chrome.twig', [
                'href' => $this->urlFormatter->href('', 'admin/layout', null, false),
                'label' => _t('LAYOUT_EDIT_NAVBAR'),
            ]);
        }

        $roles = ['footer' => 'PageFooter'];
        if (!isset($roles[$part])) {
            return '';
        }

        $tag = $this->container->get(LayoutService::class)->pageFor($roles[$part]);

        return $this->render('@core/layout/edit-chrome.twig', [
            'href' => $this->urlFormatter->href('edit', $tag, ['incomingurl' => WikiUrls::absoluteUrl()], false),
            'label' => _t('LAYOUT_EDIT_' . strtoupper($part)),
        ]);
    }

    private function addTwigFilters(): void
    {
        $this->twig->addFilter(new \Twig\TwigFilter('preg_replace', function ($subject, $pattern, $replacement) {
            return preg_replace($pattern, $replacement, (string)$subject);
        }));

        $this->twig->addFilter(new \Twig\TwigFilter('html_to_text', function ($html): string {
            $text = (string)preg_replace('~<br\s*/?>|</(p|div|li|h[1-6]|tr|blockquote)>~i', "\n", (string)$html);
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return trim((string)preg_replace("~[ \t]*\n\s*\n+~", "\n", $text));
        }));

        $this->twig->addFilter(new \Twig\TwigFilter('shorten', function ($text, mixed $limit): string {
            $text = trim((string)$text);
            $limit = (int)$limit;
            if ($limit < 1 || mb_strlen($text) <= $limit) {
                return $text;
            }
            $cut = mb_substr($text, 0, $limit - 1);
            $space = mb_strrpos($cut, ' ');
            if ($space !== false && $space > $limit * 0.6) {
                $cut = mb_substr($cut, 0, $space);
            }

            return rtrim($cut, " \t\n,;:.-–—") . '…';
        }));

        $this->twig->addFilter(new \Twig\TwigFilter('number', fn ($value, mixed $decimals = null): string => is_scalar($value) ? $this->container->get(NumberDisplay::class)->format((string)$value, NumberDisplay::decimalsFrom($decimals)) : ''));

        $this->twig->addFilter(new \Twig\TwigFilter('localdate', fn ($date, string $style = DateService::DATE): string => $this->container->get(DateService::class)->display(is_int($date) || is_string($date) || $date instanceof \DateTimeInterface ? $date : null, $style)));

        $this->twig->addFilter(new \Twig\TwigFilter('moment', function ($stamp, string $format = 'LL'): string {
            if (!is_string($stamp) || trim($stamp) === '') {
                return '';
            }

            try {
                $moment = Carbon::parse($stamp);
            } catch (\Throwable) {
                return '';
            }

            $moment->locale((string)($this->container->get(LanguageService::class)->preferredLanguage() ?? 'en'));

            return $moment->isoFormat($format);
        }));
    }

    /** Render an icon name through the Tabler sprite: accepts a sprite symbol name directly ("gauge") or a historic FontAwesome class string ("fas fa-heart", mapped via src/icon-map.json). */
    public function legacyIconToSprite(?string $classString, string $extraClass = ''): ?string
    {
        static $map = null, $spriteNames = null;
        if ($map === null) {
            $map = json_decode((string)file_get_contents(YESWIKI_PROGRAM_DIR . '/src/icon-map.json'), true) ?: [];
            unset($map['__comment']);

            preg_match_all('/<symbol id="([^"]+)"/', (string)file_get_contents(YESWIKI_PROGRAM_DIR . '/src/assets/icons.svg'), $symbols);
            $spriteNames = array_fill_keys($symbols[1], true);
        }
        foreach (explode(' ', (string)$classString) as $part) {
            $key = str_starts_with($part, 'fa-') ? substr($part, 3) : $part;
            $symbol = $map[$key] ?? (isset($spriteNames[$key]) ? $key : null);
            if ($symbol !== null) {
                $class = trim('yw-icon ' . $extraClass);

                return '<svg class="' . htmlspecialchars($class, ENT_QUOTES) . '" aria-hidden="true"><use href="' . htmlspecialchars($this->spriteUrl(), ENT_QUOTES) . '#' . htmlspecialchars($symbol, ENT_QUOTES) . '"/></svg>';
            }
        }

        return null;
    }

    /** A node's `{source, value}` icon as HTML: a sprite symbol, an emoji, or an image of the wiki's files. */
    public function renderNodeIcon(string $source, string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if ($source === 'file') {
            $url = $this->nodeIconFileUrl($value);

            return $url === null ? null : '<img class="yw-icon-image" src="' . htmlspecialchars($url, ENT_QUOTES) . '" alt="">';
        }

        return match ($source) {
            'sprite' => $this->legacyIconToSprite($value),
            'emoji' => '<span class="yw-icon-emoji" aria-hidden="true">' . htmlspecialchars($value, ENT_QUOTES) . '</span>',
            default => null,
        };
    }

    /** Where a file icon is shown from: a URL as written, a public storage path, or an uploaded file's tag. */
    private function nodeIconFileUrl(string $value): ?string
    {
        if (preg_match('#^(https?:)?//|api/files/#i', $value) === 1) {
            return $value;
        }
        if (str_contains($value, '/')) {
            try {
                return $this->container->get(Storage::class)->url($value);
            } catch (StorageException) {
                return null;
            }
        }

        return $this->urlFormatter->href('', 'api/files/' . rawurlencode($value) . '/download', ['width' => 64, 'height' => 64], false);
    }

    /** Base-absolute URL of the Tabler sprite. */
    private function spriteUrl(): string
    {
        $baseUrl = (string)$this->container->get(RuntimeConfig::class)->getValue('base_url');

        return rtrim($baseUrl, '?') . 'src/assets/icons.svg';
    }

    /**
     * @param string   $name
     * @param callable $callback
     */
    private function addTwigHelper($name, $callback): void
    {
        $function = new \Twig\TwigFunction($name, $callback);
        $this->twig->addFunction($function);
    }

    /**
     * @param string $name
     * @param mixed  $options the value the template sees under that name
     */
    public function addGlobal($name, $options): void
    {
        $this->twig->addGlobal($name, $options);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function renderFromString(string $templateString, array $data = []): string
    {
        return $this->twig->createTemplate(WikiActionSyntax::rewrite($templateString))->render($data);
    }

    /** A squelette compiled as a Twig template, so its `head` and `body` blocks can be rendered independently -- and therefore out of order (ticket 15, ADR-0014). */
    public function createSquelette(string $source): \Twig\TemplateWrapper
    {
        return $this->twig->createTemplate(WikiActionSyntax::rewrite($source));
    }

    /**
     * @param array<string, mixed> $data
     */
    public function renderFromStringNoEscape(string $templateString, array $data = []): string
    {
        $wrapped = '{% autoescape false %}' . WikiActionSyntax::rewrite($templateString) . '{% endautoescape %}';

        return $this->twig->createTemplate($wrapped)->render($data);
    }

    /**
     * Render an untrusted Twig string in a locked-down sandbox environment.
     *
     * @param array<string, mixed> $data
     */
    public function renderSandboxedFromStringNoEscape(string $templateString, array $data = []): string
    {
        $loader = new \Twig\Loader\ArrayLoader(['__sem__' => $templateString]);
        $twig = new \Twig\Environment($loader, ['autoescape' => false]);

        $policy = new \Twig\Sandbox\SecurityPolicy(
            ['if', 'for', 'set'],
            [
                'abs', 'batch', 'capitalize', 'date', 'default',
                'e', 'escape', 'filter', 'first', 'format',
                'join', 'json_encode', 'keys', 'last', 'length', 'lower',
                'map', 'merge', 'nl2br', 'number_format', 'raw',
                'reduce', 'replace', 'reverse', 'round', 'slice',
                'sort', 'split', 'striptags', 'title', 'trim', 'upper',
            ],
            [],
            [],
            ['date', 'fileUrl', 'format', 'markdown', 'max', 'min', 'random', 'range']
        );
        $twig->addExtension(new \Twig\Extension\SandboxExtension($policy, true));

        $baseUrl = $this->urlFormatter->getBaseUrl();
        $uploadPath = AttachedFilePaths::UPLOAD_DIR;
        $twig->addFunction(new \Twig\TwigFunction('fileUrl', function (string $fileName) use ($baseUrl, $uploadPath): string {
            if (RemoteImageCache::isRemote($fileName)) {
                return $fileName;
            }

            return $baseUrl . '/' . $uploadPath . $fileName;
        }));
        $twig->addFunction(new \Twig\TwigFunction('format', function ($text): string {
            return $this->container->get(MarkdownFormatterService::class)->format((string)$text);
        }));
        $twig->addFunction(new \Twig\TwigFunction('markdown', function ($html): string {
            return $this->container->get(HtmlToMarkdown::class)->convert(is_string($html) ? $html : '');
        }));

        return $twig->render('__sem__', $data);
    }

    /**
     * Render a template as a complete page: the squelette around the rendered template.
     *
     * @param array<string,mixed> $data
     */
    public function renderFullPage(string $templatePath, array $data = []): string
    {
        return $this->renderPage($this->render($templatePath, $data));
    }

    /** $content wrapped in the wiki's page skeleton. */
    public function renderPage(string $content): string
    {
        return $this->container->get(ThemeManager::class)->renderPage($content);
    }

    /** The document head alone, for a surface supplying its own body. */
    public function renderHead(): string
    {
        return $this->container->get(ThemeManager::class)->renderHead();
    }

    /** Opening tag of a wiki-target form (historic Wiki::FormOpen()). */
    public function formOpen(mixed $method = '', mixed $tag = '', string $formMethod = 'post', string $class = ''): string
    {
        return $this->render('@core/_form-open.twig', compact(['method', 'tag', 'formMethod', 'class']));
    }

    /** Historic Wiki::FormClose(). */
    public function formClose(): string
    {
        return "</form>\n";
    }

    /** render() with errors swallowed into an inline alert (historic Wiki::render()) -- for legacy fragments where a template failure must not take the page down. */
    public function renderSafely(mixed $templatePath, mixed $data): string
    {
        try {
            return $this->render($templatePath, $data);
        } catch (\Exception $e) {
            return '<div class="alert alert-danger">Error rendering ' . $templatePath . ': ' . $e->getMessage() . '</div>' . "\n";
        }
    }

    /** Template names are stored data ({{entrylist template="X.tpl.html"}} in page bodies, per-page metadata): historical .tpl.html names resolve to their Twig successors since the tpl.html engine died (ticket 07). */
    public static function resolveLegacyTemplateName(string $templatePath): string
    {
        return preg_replace('/\.tpl\.html$/i', '.twig', $templatePath) ?? $templatePath;
    }

    /** Puts an override directory created after boot in front of its namespace. */
    public function addOverrideDirectory(string $directory, string $namespace): void
    {
        if (!$this->searchPath->exists($directory) || in_array(rtrim($directory, '/'), $this->twigLoader->getPaths($namespace), true)) {
            return;
        }
        $this->twigLoader->prependPath($directory, $namespace);
    }

    /**
     * @param string $templatePath
     */
    public function hasTemplate($templatePath): bool
    {
        return $this->loader->exists(self::resolveLegacyTemplateName($templatePath));
    }

    /**
     * Whether a template *compiles*, without rendering it or writing it anywhere.
     *
     * @throws \Twig\Error\Error which carries the line number
     */
    public function parseTemplateSource(string $name, string $source): void
    {
        $this->twig->parse($this->twig->tokenize(new \Twig\Source($this->wikiActionLoader->compile($source), $name)));
    }

    /**
     * Render a Twig template.
     *
     * @param string               $templatePath
     * @param array<string, mixed> $data
     *
     * @return string
     *
     * @throws TemplateNotFound when no template matches (template names can be
     *                          stored user data, so this must stay catchable)
     */
    public function render($templatePath, $data = [])
    {
        $templatePath = self::resolveLegacyTemplateName($templatePath);
        if (!$this->loader->exists($templatePath)) {
            throw new TemplateNotFound(_t('TEMPLATE_FILE_NOT_FOUND') . " : $templatePath");
        }
        $data = array_merge($data, [
            'config' => $this->container->get(RuntimeConfig::class)->all(),
        ]);

        return $this->twig->render($templatePath, $data);
    }

    /**
     * The translation with its own entities decoded, but not those of the parameters put into it.
     *
     * @param array<string, mixed> $params
     */
    public static function translateDecoded(string $key, array $params = []): string
    {
        $placeholders = [];
        foreach ($params as $name => $value) {
            $text = is_scalar($value) || $value instanceof \Stringable ? (string)$value : '';
            $placeholders['%{' . $name . '}'] = $text;
            $placeholders['{' . $name . '}'] = $text;
        }

        return strtr(html_entity_decode(_t($key)), $placeholders);
    }
}
