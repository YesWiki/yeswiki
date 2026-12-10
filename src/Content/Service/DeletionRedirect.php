<?php

namespace YesWiki\Content\Service;

use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Kernel\Service\WikiUrls;

/** Where a visitor goes once a page is deleted, so they never land back on the page that is gone. */
class DeletionRedirect
{
    public const RELOAD_PARENT = 'reload-parent';

    public function __construct(private UrlFormatter $urlFormatter, private RuntimeConfig $config)
    {
    }

    /** The url to send the visitor to after deleting $tag, or RELOAD_PARENT when $tag was shown in an iframe whose page must reload instead. */
    public function after(string $tag, string $incomingUrl): string
    {
        $incomingUrl = str_replace(["&action=voir_fiche&tag=$tag", '&message=ajout_ok'], '', $incomingUrl);
        if ($incomingUrl === '') {
            return $this->homeUrl();
        }
        if (!$this->shows($incomingUrl, $tag)) {
            return $incomingUrl;
        }

        return WikiUrls::iframeSuffixFor($incomingUrl) === 'iframe' ? self::RELOAD_PARENT : $this->homeUrl();
    }

    /** The home page, through the iframe handler when $inFrame. */
    public function homeUrl(bool $inFrame = false): string
    {
        return $this->urlFormatter->href($inFrame ? 'iframe' : '', (string)$this->config['root_page'], null, false);
    }

    /** Whether $url is $tag's own page, under any handler. */
    private function shows(string $url, string $tag): bool
    {
        $page = $this->withoutScheme($this->urlFormatter->href('', $tag, null, false));
        $url = $this->withoutScheme($url);
        if (stripos($url, $page) !== 0) {
            return false;
        }
        $next = substr($url, strlen($page), 1);

        return in_array($next, ['', '/', '&', '?', '#'], true);
    }

    private function withoutScheme(string $url): string
    {
        return (string)preg_replace('#^https?://#i', '', $url);
    }
}
