<?php

namespace YesWiki\Render\Handler;

use YesWiki\Content\Controller\EntryController;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Content\Service\UnsavedText;
use YesWiki\Core\YesWikiHandler;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\PasswordForEditingService;
use YesWiki\Kernel\Performable\RegisteredHandler;
use YesWiki\Kernel\Service\AssetRegistry;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Render\Service\Performer;
use YesWiki\Render\Service\ThemeManager;

class EditIframeHandler extends YesWikiHandler implements RegisteredHandler
{
    /** `/PageName/editiframe` -- stated, not inferred from the filename. */
    public static function performableName(): string
    {
        return 'editiframe';
    }

    /**
     * @return string a full HTML document for the edit iframe
     */
    public function run()
    {
        $output = '';
        $bodyClass = 'yeswiki-iframe-body';

        $mayEdit = $this->getService(AclService::class)->mayEditContent()
            || $this->getService(Suggestions::class)->offeredOn((string)$this->getService(PageContext::class)->getTag());
        $unsaved = $mayEdit ? null : $this->getService(UnsavedText::class)->of($this->getRequest(), (string)$this->getService(PageContext::class)->getTag());
        if ($unsaved !== null) {
            $output = '<div class="yeswiki-page-widget page-widget page">' . $unsaved;
        } elseif ($mayEdit && $this->getService(AclService::class)->hasAccess('read')) {
            $passwordForEditingService = $this->getService(PasswordForEditingService::class);
            if ($this->isWikiHibernated()) {
                $buffer = $this->getMessageWhenHibernated();
            } else {
                list($state, $message) = $passwordForEditingService->isGrantedPasswordForEditing();
                if (!$state) {
                    $buffer = $message;
                } else {
                    $entryManager = $this->getService(EntryManager::class);
                    $entryController = $this->getService(EntryController::class);

                    if ($entryManager->isEntry($this->getService(PageContext::class)->getTag())) {
                        $buffer = $entryController->update($this->getService(PageContext::class)->getTag());
                    } else {
                        ob_start();
                        $buffer = $this->getService(Performer::class)->run('edit', 'handler', []);
                        $buffer = ob_get_contents() . $buffer;
                        ob_end_clean();
                    }
                }
            }

            $this->getService(AssetRegistry::class)->addJsFile('javascripts/bazar.js', true, true);
            $output .= '<div class="yeswiki-page-widget page-widget page">' . "\n";

            $output .= $this->getService(UrlFormatter::class)->throughIframeHandler($buffer);
        } else {
            $bodyClass .= ' login-body';
            $output = '<div class="yeswiki-page-widget page-widget page" ' . $this->getService(MarkdownFormatterService::class)->format('{{doubleclick iframe="1"}}')
                . '>' . "\n";

            if ($contenu = $this->getService(PageManager::class)->getOne('PageLogin')) {
                $output .= $this->getService(UrlFormatter::class)->throughIframeHandler($this->getService(MarkdownFormatterService::class)->format(PageBody::content($contenu['body'])));
            } else {
                $output .= '<div class="vertical-center white-bg">' . "\n"
                    . '<div class="alert alert-danger alert-error">' . "\n"
                    . _t('LOGIN_NOT_AUTORIZED') . '. ' . _t('LOGIN_PLEASE_REGISTER') . '.' . "\n"
                    . '</div>' . "\n"
                    . $this->getService(UrlFormatter::class)->throughIframeHandler($this->getService(MarkdownFormatterService::class)->format('{{login template="login-form.twig" signupurl="0"}}' . "\n\n"))
                    . '</div><!-- end .vertical-center -->' . "\n";
            }
        }

        $output .= '</div><!-- end .page-widget -->' . "\n";

        if (isset($_GET['edit']) && $_GET['edit'] == '1') {
            $output .= $this->getService(MarkdownFormatterService::class)->format('{{editbar}}');
        }
        $this->getService(AssetRegistry::class)->addJsFile('javascripts/iframe-height.js');

        return $this->getService(ThemeManager::class)->renderIframe($output, $bodyClass);
    }
}
