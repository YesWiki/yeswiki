<?php

namespace YesWiki\Content\Handler;

use YesWiki\Admin\Service\Onboarding;
use YesWiki\Content\Controller\EntryController;
use YesWiki\Content\Controller\FormController;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Entity\Translations;
use YesWiki\Content\Service\ContentTypeResolver;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\PageViewAppendices;
use YesWiki\Content\Service\SemanticTransformer;
use YesWiki\Content\Service\TranslatableContent;
use YesWiki\Content\Service\Trash;
use YesWiki\Core\YesWikiHandler;
use YesWiki\Federation\Service\ActivityPubLog;
use YesWiki\Federation\Service\ActivityPubService;
use YesWiki\Identity\Action\LoginAction;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Performable\RegisteredHandler;
use YesWiki\Kernel\Service\AssetRegistry;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\InclusionStack;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\Redirector;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Kernel\Service\WikiUrls;
use YesWiki\Render\Action\RedirectAction;
use YesWiki\Render\Service\LinkRenderer;
use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Render\Service\TemplateEngine;
use YesWiki\Render\Service\ThemeResolutionError;
use YesWiki\Search\Service\TagsManager;

/** `/PageName/show` -- converted from the procedural handlers/page/show.php by ticket 06. */
class ShowHandler extends YesWikiHandler implements RegisteredHandler
{
    public static function performableName(): string
    {
        return 'show';
    }

    public function run(): string
    {
        ob_start();
        try {
            $this->emitBefore();
            $this->emit();
        } catch (\Throwable $t) {
            $this->output .= (string)ob_get_clean();

            throw $t;
        }

        return $this->emitAfter((string)ob_get_clean());
    }

    /** Ran as a before-callback until ticket 06 merged it in. */
    private function emitBefore(): void
    {
        $entryManager = $this->getService(EntryManager::class);
        $accept = is_string($_SERVER['HTTP_ACCEPT'] ?? null) ? $_SERVER['HTTP_ACCEPT'] : '';
        $wantsActivity = str_contains($accept, 'application/activity+json')
            || (str_contains($accept, 'application/ld+json') && str_contains($accept, 'activitystreams'));

        if ($wantsActivity && $this->getService(PageContext::class)->getPage() === null) {
            $this->getService(ActivityPubLog::class)->served(null, $this->getRequest(), 404);
            http_response_code(404);
            header('Content-type: application/activity+json; charset=UTF-8');
            $this->getService(Redirector::class)->terminate((string)json_encode(['error' => 'Not found']));
        }

        $tag = $this->getService(PageContext::class)->getTag();
        if ($this->getService(PageManager::class)->typeOf($tag) === PageType::TEMPLATE && $this->getService(AclService::class)->hasAccess('read')) {
            $path = (string)($this->getService(PageManager::class)->getOne($tag, null, false, true)['body']['path'] ?? '');
            $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', 'admin/custom-templates', ['file' => $path], false));
        }

        if ($entryManager->isEntry($this->getService(PageContext::class)->getTag()) && $this->getService(AclService::class)->hasAccess('read')) {
            if ($wantsActivity) {
                $this->serveActivityObject($entryManager);
            }
            if (str_contains($accept, 'application/json') || str_contains($accept, 'application/ld+json')) {
                $semantic = str_contains($accept, 'application/ld+json');
                $contentType = $semantic ? 'application/ld+json' : 'application/json';

                header("Content-type: $contentType; charset=UTF-8");
                header('Access-Control-Allow-Origin: *');

                $entry = $entryManager->getOne($this->getService(PageContext::class)->getTag());

                if ($semantic) {
                    $form = $this->getService(FormManager::class)->getOne($entry['form_id'] ?? null);
                    $semanticFiche = $form === null
                        ? []
                        : $this->getService(SemanticTransformer::class)->convertToSemanticData($form, $entry);
                    $this->getService(Redirector::class)->terminate((string)json_encode($semanticFiche));
                } else {
                    $this->getService(Redirector::class)->terminate((string)json_encode($entry));
                }
            } else {
                $this->getService(AssetRegistry::class)->addJsFile('javascripts/bazar.js', true, true);
            }
        }

        $this->getService(AssetRegistry::class)->addJsFile('javascripts/tag.js');

        $pageContext = $this->getService(PageContext::class);
        $body = ($pageContext->getPage() ?? [])['body'] ?? [];
        if (is_array($body) && Translations::carries($body)) {
            $translatable = $this->getService(TranslatableContent::class);
            $pageContext->setPageField('body', $translatable->forReader(
                $body,
                $translatable->sourceLanguageOfPage($pageContext->getMetadata())
            ));
        }
    }

    /** Answers a fediverse server asking for an entry with the object its form publishes, when the form is an actor. */
    private function serveActivityObject(EntryManager $entryManager): void
    {
        $entry = $entryManager->getOne($this->getService(PageContext::class)->getTag());
        $form = is_array($entry) ? $this->getService(FormManager::class)->getOne($entry['form_id'] ?? null) : null;
        $activityPub = $this->getService(ActivityPubService::class);
        if (!is_array($form) || !$activityPub->hasActor($form)) {
            return;
        }
        if (!$activityPub->publishes($form, $entry)) {
            $this->getService(ActivityPubLog::class)->served((string)$form['id'], $this->getRequest(), 404);
            http_response_code(404);
            header('Content-type: application/activity+json; charset=UTF-8');
            $this->getService(Redirector::class)->terminate((string)json_encode(['error' => 'Not found']));
        }
        $this->getService(ActivityPubLog::class)->served((string)$form['id'], $this->getRequest(), 200);
        header('Content-type: application/activity+json; charset=UTF-8');
        header('Access-Control-Allow-Origin: *');
        $this->getService(Redirector::class)->terminate((string)json_encode(
            ['@context' => 'https://www.w3.org/ns/activitystreams'] + $activityPub->entryObject($form, $entry),
            JSON_UNESCAPED_SLASHES
        ));
    }

    /** Ran as an after-callback until ticket 06 merged it in. */
    private function emitAfter(string $plugin_output_new): string
    {
        ob_start();

        $entryManager = $this->getService(EntryManager::class);

        if ($entryManager->isEntry($this->getService(PageContext::class)->getTag())) {
            $this->getService(AssetRegistry::class)->addJsFile('javascripts/bazar.js', true, true);

            $entry = $entryManager->getOne($this->getService(PageContext::class)->getTag());

            $replace = '<input type="hidden" name="body" value="' . htmlspecialchars((string)json_encode($entry), ENT_COMPAT, YW_CHARSET) . '" />';
            foreach (['revision', 'time'] as $address) {
                if (isset($_GET[$address]) && is_string($_GET[$address])) {
                    $replace = '<input type="hidden" name="' . $address . '" value="' . htmlspecialchars($_GET[$address], ENT_COMPAT, YW_CHARSET) . '">' . "\n" . $replace;
                }
            }
            $plugin_output_new = preg_replace(
                '/\<input type=\"hidden\" name=\"body\" value=\".*\" \/\>/Uis',
                $replace,
                $plugin_output_new
            ) ?? $plugin_output_new;
        }

        $plugin_output_new = str_replace('onload="alert(\'' . _t('EDIT_NO_CHANGE_MSG') . '\');"', '', $plugin_output_new);

        $missingTheme = $this->getService(ThemeResolutionError::class)->takeMissingTheme();
        if ($missingTheme !== null) {
            $plugin_output_new = '<div class="yw-alert yw-alert--danger"><a href="#" data-yw-dismiss="alert" class="yw-close">&times;</a><strong>'
                . _t('TEMPLATE_NO_THEME_FILES') . ' :</strong><br />themes/' . $missingTheme['theme'] . '/squelettes/' . $missingTheme['squelette']
                . '<br />themes/' . $missingTheme['theme'] . '/styles/' . $missingTheme['style']
                . '<br><strong>' . _t('TEMPLATE_DEFAULT_THEME_USED') . '</strong>.</div>' . "\n" . $plugin_output_new;
        }

        if (!$this->getService(AclService::class)->hasAccess('read')) {
            $output = str_replace(
                '<i>' . _t('LOGIN_NOT_AUTORIZED') . '</i>',
                '<div class="yw-alert yw-alert--danger">' .
                    _t('LOGIN_NOT_AUTORIZED') . ', ' . _t('LOGIN_PLEASE_REGISTER') . '.' .
                    '</div>' . "\n" .
                    $this->getService(TemplateEngine::class)->render('@core/account/login.twig'),
                $plugin_output_new
            );
            $this->getService(Redirector::class)->terminate($output);
        }

        $aclService = $this->getService(AclService::class);
        $entryManager = $this->getService(EntryManager::class);
        $tagsManager = $this->getService(TagsManager::class);

        $tag = $this->getService(PageContext::class)->getTag();

        $renderedThroughAForm = !empty($tag)
            && $this->getService(ContentTypeResolver::class)->formFor($tag) !== null;
        if (!$this->params->get('hide_keywords') && (bool)$this->getService(PageContext::class)->getPage() && !empty($tag) && $aclService->hasAccess('read', $tag) && !$renderedThroughAForm) {
            $tags = array_column($tagsManager->getAll($tag), 'value');
            if (!empty($tags)) {
                $output = $this->render('@core/tags-at-page-bottom.twig', [
                    'pageTag' => $tag,
                    'tags' => $tags,
                ]);
                $replaced = preg_replace('/\<hr class=\"hr_clear\" \/\>/', "$output\n<hr class=\"hr_clear\" />", $plugin_output_new);
                if (!empty($replaced)) {
                    $plugin_output_new = $replaced;
                }
            }
        }

        return $plugin_output_new . (string)ob_get_clean();
    }

    /**
     * The form this tag holds, when the row is one (ticket 63): its screen is the form's, not a page's.
     *
     * @return array<string, mixed>|null
     */
    private function formAtThisTag(): ?array
    {
        $tag = $this->getService(PageContext::class)->getTag();
        if ($this->getService(PageManager::class)->typeOf($tag) !== PageType::FORM) {
            return null;
        }

        return $this->getService(FormManager::class)->getOne($tag);
    }

    private function emit(): void
    {
        ob_start();

        $trace = RedirectAction::chain((string)$this->getService(CurrentRequest::class)->get()->query->get(RedirectAction::FROM, ''));
        if ($trace !== []) {
            $prevpage = $this->getService(PageManager::class)->getOne($trace[count($trace) - 1]);
            echo '<div class="redirectfrom"><em>(' . str_replace('{linkFrom}', $this->getService(LinkRenderer::class)->link($prevpage['tag'] ?? '', 'edit'), _t('REDIRECTED_FROM')) . ")</em></div>\n";
        }

        $onboarding = $this->getService(Onboarding::class);
        if (!$this->getService(PageContext::class)->getPage() && $this->getService(PageContext::class)->getTag() === $onboarding->rootPage() && $onboarding->isPending()) {
            echo $this->getService(TemplateEngine::class)->render('@core/onboarding.twig', [
                'is_admin' => $this->getService(AclService::class)->isAdmin(),
                'starters' => $onboarding->starters(),
                'activitypub_by_default' => $onboarding->publishesOnTheFediverseByDefault(),
                'sign_in_url' => $this->getService(UrlFormatter::class)->href('', 'user', [
                    LoginAction::RETURN_PARAM => $this->getService(UrlFormatter::class)->href('', $onboarding->rootPage()),
                ], false),
            ]);
        } elseif ($HasAccessRead = $this->getService(AclService::class)->hasAccess('read')) {
            if (!$this->getService(PageContext::class)->getPage() && $this->getService(PageManager::class)->isTrashed((string)$this->getService(PageContext::class)->getTag())) {
                $tag = (string)$this->getService(PageContext::class)->getTag();
                echo $this->getService(TemplateEngine::class)->render('@core/trashed-page.twig', [
                    'tag' => $tag,
                    'mayRestore' => $this->getService(Trash::class)->mayHandle($tag),
                ]);
            } elseif (!$this->getService(PageContext::class)->getPage()) {
                echo str_replace(
                    ['{beginLink}', '{endLink}'],
                    ["<a href=\"{$this->getService(UrlFormatter::class)->href('edit')}\">", '</a>'],
                    _t('NOT_FOUND_PAGE')
                );
            } else {
                if ($this->getService(PageContext::class)->getPage()['parent']) {
                    echo '<div class="commentinfo">' . str_replace(
                        ['{tag}', '{user}', '{time}'],
                        [$this->getService(LinkRenderer::class)->linkToPage($this->getService(PageContext::class)->getPage()['parent'], '', ''), $this->getService(MarkdownFormatterService::class)->format($this->getService(PageContext::class)->getPage()['user']), $this->getService(PageContext::class)->getPage()['time']],
                        _t('COMMENT_INFO')
                    ) . '</div>';
                }

                if ($this->getService(PageContext::class)->getPage()['latest'] == 'N') {
                    echo '<div class="alert alert-info">' . "\n";
                    echo str_replace(['{link}', '{time}'], ["<a href=\"{$this->getService(UrlFormatter::class)->href()}\">{$this->getService(PageContext::class)->getTag()}</a>", $this->getService(PageContext::class)->getPage()['time']], _t('REVISION_IS_ARCHIVE_OF_TAG_ON_TIME'));

                    if ($this->getService(AclService::class)->hasAccess('write')) {
                        $latest = $this->getService(PageManager::class)->getOne($this->getService(PageContext::class)->getTag()); ?>
                        <?php
                        echo $this->getService(TemplateEngine::class)->formOpen(WikiUrls::iframeSuffixFor() ? 'editiframe' : 'edit', '', 'get'); ?>
                        <input type="hidden" name="revision" value="<?php echo (int)$this->getService(PageContext::class)->getPage()['id']; ?>" />
                        <input class="btn btn-primary" type="submit" value="<?php echo _t('EDIT_ARCHIVED_REVISION'); ?>" />
                        <?php echo $this->getService(TemplateEngine::class)->formClose(); ?>
        <?php
                    }

                    echo '</div>' . "\n";
                }

                $this->getService(InclusionStack::class)->register($this->getService(PageContext::class)->getTag());

                $form = $this->formAtThisTag();
                if ($form !== null) {
                    echo $this->getService(FormController::class)->show($form);
                } elseif ($this->getService(ContentTypeResolver::class)->formFor($this->getService(PageContext::class)->getTag()) !== null) {
                    $entryController = $this->getService(EntryController::class);
                    $shown = $this->getService(PageContext::class)->getPage();
                    echo $entryController->view($this->getService(PageContext::class)->getTag(), ($shown['latest'] ?? 'Y') === 'Y' ? '' : (int)$shown['id']);
                } else {
                    echo $this->getService(MarkdownFormatterService::class)->formatPage($this->getService(PageContext::class)->getPage());
                }
                $this->getService(InclusionStack::class)->unregisterLast();
            }
        } else {
            echo '<i>' . _t('LOGIN_NOT_AUTORIZED') . '</i>';
        }
        ?>
        <hr class="hr_clear" />

        <?php

        $pageTag = $this->getService(PageContext::class)->getTag();
        foreach ($this->getService(PageViewAppendices::class)->all() as $appendix) {
            echo $appendix->appendToPageView($pageTag);
        }

        $content = ob_get_clean();
        echo $this->getService(TemplateEngine::class)->renderPage((string)$content);
    }
}
