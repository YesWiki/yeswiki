<?php

namespace YesWiki\Content\Handler;

use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use YesWiki\Content\Service\DeletionRedirect;
use YesWiki\Content\Service\PageOperationsService;
use YesWiki\Core\YesWikiHandler;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Kernel\Performable\RegisteredHandler;
use YesWiki\Kernel\Service\FlashMessageService;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\Redirector;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\LinkRenderer;
use YesWiki\Render\Service\TemplateEngine;

/** `/PageName/deletepage`: asks to confirm, deletes the page, then sends the visitor back where they came from. */
class DeletepageHandler extends YesWikiHandler implements RegisteredHandler
{
    public static function performableName(): string
    {
        return 'deletepage';
    }

    public function run(): string
    {
        ob_start();
        try {
            $this->emit();
        } catch (\Throwable $t) {
            $this->output .= (string)ob_get_clean();

            throw $t;
        }

        return (string)ob_get_clean();
    }

    /** A page that reloads the page framing it, or opens $home when it is not framed and $homeInFrame when the frame's parent cannot be reached. */
    public static function reloadParentPage(string $home, string $homeInFrame): string
    {
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES;

        return '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><script>'
            . 'if (window.parent === window) { window.location.href = ' . json_encode($home, $flags) . ' }'
            . ' else { try { window.parent.location.reload() } catch (e) { window.location.href = ' . json_encode($homeInFrame, $flags) . ' } }'
            . '</script></body></html>';
    }

    private function emit(): void
    {
        $csrfTokenManager = $this->getService(CsrfTokenManager::class);
        $csrfTokenChecker = $this->getService(CsrfTokenChecker::class);

        $incomingurl = '';
        if (!empty($_REQUEST['incomingurl'])) {
            $incomingurl = filter_var($_REQUEST['incomingurl'], FILTER_VALIDATE_URL);
        }
        $redirectToIncoming = false;
        $hasBeenDeleted = false;

        if ($this->getService(AclService::class)->isOwner() || $this->getService(AclService::class)->isAdmin()) {
            $incomingUrlParam = '';
            $cancelUrl = $this->getService(UrlFormatter::class)->href();
            if (!empty($incomingurl)) {
                $withoutExtraParams = strtok($incomingurl, '&');
                if ($withoutExtraParams != $this->getService(UrlFormatter::class)->href()) {
                    $incomingUrlParam = '&incomingurl=' . urlencode($incomingurl);
                    $cancelUrl = $incomingurl;
                }
            }

            $tag = $this->getService(PageContext::class)->getTag();
            if (!isset($_GET['confirme']) || !($_GET['confirme'] == 'oui')) {
                $msg = '<form action="' . $this->getService(UrlFormatter::class)->href('deletepage', '', 'confirme=oui' . $incomingUrlParam);
                $msg .= '" method="post" style="display: inline">' . "\n";
                $msg .= str_replace('{tag}', $this->getService(LinkRenderer::class)->link($tag), _t('DELETEPAGE_CONFIRM')) . "\n";
                $msg .= '</br></br>';
                $msg .= '<input type="hidden" name="csrf-token" value="' . htmlentities($csrfTokenManager->getToken('main')) . '">';
                $msg .= '<input type="submit" class="yw-btn yw-btn--danger" value="' . _t('DELETEPAGE_DELETE') . '" ';
                $msg .= 'style="vertical-align: middle; display: inline" />' . "\n";
                $msg .= "</form>\n";
                $msg .= '<form action="' . $cancelUrl . '" method="post" style="display: inline">' . "\n";
                $msg .= '<input type="submit" value="' . _t('DELETEPAGE_CANCEL') . '" class="yw-btn" style="vertical-align: middle; display: inline" />' . "\n";
                $msg .= "</form></span>\n";
            } else {
                try {
                    $csrfTokenChecker->checkToken('main', 'POST', 'csrf-token', false);
                    $hasBeenDeleted = $this->getService(PageOperationsService::class)->delete($tag);
                    if ($hasBeenDeleted) {
                        $msg = str_replace('{tag}', $tag, _t('DELETEPAGE_MESSAGE'));
                        $redirectToIncoming = !empty($incomingurl);
                    } else {
                        $msg = $this->getService(TemplateEngine::class)->renderSafely('@core/alert-message-with-back.twig', [
                            'type' => 'danger',
                            'message' => _t('DELETEPAGE_NOT_DELETED'),
                        ]);
                    }
                } catch (TokenNotFoundException $th) {
                    $msg = $this->getService(TemplateEngine::class)->renderSafely('@core/alert-message-with-back.twig', [
                        'type' => 'danger',
                        'message' => _t('DELETEPAGE_NOT_DELETED') . ' ' . $th->getMessage(),
                    ]);
                }
            }
        } else {
            $msg = '<p><em>' . _t('DELETEPAGE_NOT_OWNER') . "</em></p>\n";
        }

        if ($hasBeenDeleted) {
            $this->getService(FlashMessageService::class)->setMessage($msg);
            $deletionRedirect = $this->getService(DeletionRedirect::class);
            $target = $deletionRedirect->after($tag, $redirectToIncoming ? (string)$incomingurl : '');
            if ($target === DeletionRedirect::RELOAD_PARENT) {
                echo self::reloadParentPage($deletionRedirect->homeUrl(), $deletionRedirect->homeUrl(true));
                header("Content-Security-Policy: frame-ancestors 'self' *;", true);

                return;
            }
            $this->getService(Redirector::class)->redirect($target);
        }

        echo $this->getService(TemplateEngine::class)->renderPage($msg . "\n");
    }
}
