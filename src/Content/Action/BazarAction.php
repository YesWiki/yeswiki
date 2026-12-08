<?php

namespace YesWiki\Content\Action;

use Symfony\Component\HttpFoundation\Request;
use YesWiki\Content\Controller\EntryController;
use YesWiki\Content\Controller\FormController;
use YesWiki\Content\Controller\ListController;
use YesWiki\Content\Service\BazarListService;
use YesWiki\Content\Service\FormManager;
use YesWiki\Core\YesWikiAction;
use YesWiki\Identity\Service\RequestGuard;
use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Component\Component;
use YesWiki\Kernel\Component\ProvidesComponents;
use YesWiki\Kernel\Component\Setting;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Service\AssetRegistry;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\Redirector;
use YesWiki\Kernel\Service\UrlFormatter;

class BazarAction extends YesWikiAction implements RegisteredAction, ProvidesComponents
{
    /** `{{bazar}}` in page content -- stated, not inferred from the filename. */
    public static function performableName(): string
    {
        return 'bazar';
    }

    public function components(): array
    {
        return [
            Component::for('bazar')
                ->category(Category::Forms)
                ->label(_t('AB_bazar_action_label'))
                ->icon('square-plus')
                ->pin('showmenu', '0')
                ->pin('view', 'saisir')
                ->description(_t('AB_bazar_action_description'))
                ->previewHeight('450px')
                ->settings(
                    EntryListAction::formSetting(),
                    Setting::page('redirecturl')
                        ->label(_t('AB_bazar_action_redirecturl_label')),
                ),
        ];
    }

    public const URL_VIEW_PARAM = 'view';
    public const URL_ACTION_PARAM = 'action';

    public const VIEW_DEFAULT = 'formulaire';
    public const VIEW_SEARCH = 'consulter';
    public const VIEW_CREATE = 'saisir';
    public const VIEW_FORMS = 'formulaire';
    public const VIEW_LISTS = 'listes';
    public const VIEW_IMPORT = 'importer';
    public const VIEW_EXPORT = 'exporter';
    public const VIEW_SUBSCRIPTIONS = 'abonnements';

    public const ACTION_SEARCH = 'recherche';
    public const ACTION_ENTRY_VIEW = 'voir_fiche';
    public const SEARCH_PAGINATION = 50;
    public const ACTION_ENTRY_CREATE = 'saisir_fiche';
    public const ACTION_ENTRY_EDIT = 'modif_fiche';
    public const ACTION_ENTRY_DELETE = 'supprimer';

    public const ACTION_FORM_CREATE = 'new';
    public const ACTION_FORM_EDIT = 'modif';
    public const ACTION_FORM_DELETE = 'delete';
    public const ACTION_FORM_CONFIRM_DELETE = 'confirm_delete';
    public const ACTION_FORM_EMPTY = 'empty';
    public const ACTION_FORM_CONFIRM_EMPTY = 'confirm_empty';
    public const ACTION_FORM_CLONE = 'clone';
    public const ACTION_CHOOSE_FORM = 'choisir_type_fiche';

    public const ACTION_LIST_CREATE = 'saisir_liste';
    public const ACTION_LIST_EDIT = 'modif_liste';
    public const ACTION_LIST_DELETE = 'supprimer_liste';

    public const ACTION_SUBSCRIPTION_LIST = 'list';
    public const ACTION_SUBSCRIPTION_ADD = 'add';
    public const ACTION_SUBSCRIPTION_REMOVE = 'remove';
    public const ACTION_ABONNEMENT_SYNC = 'sync';
    public const ACTION_SUBSCRIPTION_ACCEPT = 'accept';

    public const ACTION_PUBLIER = 'publier';
    public const ACTION_PAS_PUBLIER = 'pas_publier';

    public function formatArguments($arg)
    {
        $redirecturl = (string)$this->sanitizedGet('redirecturl', function () use ($arg) {
            return $arg['redirecturl'] ?? '';
        });

        if (!empty($redirecturl)) {
            $wikiLink = $this->getService(UrlFormatter::class)->extractLinkParts((substr($redirecturl, 0, 1) == '?') ? substr($redirecturl, 1) : $redirecturl);
            if ($wikiLink) {
                $tag = $wikiLink['tag'];
                $method = $wikiLink['method'];
                $params = $wikiLink['params'];
                $redirecturl = $this->getService(UrlFormatter::class)->href($method, $tag, $params, false);
            }
        }

        $req = $this->getRequest();
        $reqIdTypeAnnonce = CurrentRequest::input($req, 'form_id');
        $reqId = CurrentRequest::input($req, 'id');
        $vIDs = (isset($reqIdTypeAnnonce) && trim($reqIdTypeAnnonce) != ''
                ? $reqIdTypeAnnonce
                : (isset($reqId) && trim($reqId) != ''
                    ? $reqId
                    : (isset($arg['form_id']) && trim($arg['form_id']) != ''
                        ? $arg['form_id']
                        : (isset($arg['id']) && trim($arg['id']) != ''
                        ? $arg['id']
                        : ''))));

        $vBazarListService = $this->getService(BazarListService::class);

        $vIDs = $vBazarListService->getIDs($vIDs);

        return [
            self::URL_ACTION_PARAM => $this->sanitizedGet(self::URL_ACTION_PARAM, function () use ($arg) {
                return $arg[self::URL_ACTION_PARAM] ?? null;
            }),
            self::URL_VIEW_PARAM => $this->sanitizedGet(self::URL_VIEW_PARAM, function () use ($arg) {
                return $arg[self::URL_VIEW_PARAM] ?? self::VIEW_DEFAULT;
            }),

            'showmenu' => $this->sanitizedGet('showmenu', function () use ($arg) {
                return $arg['showmenu'] ?? $this->params->get('baz_menu');
            }),

            'id' => $vIDs,

            'redirecturl' => $redirecturl,
        ];
    }

    /**
     * check if get is scalar then return it or result of callback.
     *
     * @return scalar
     */
    protected function sanitizedGet(string $key, callable $callback)
    {
        $val = $this->getRequest()->query->get($key);

        return isset($val) ? $val : $callback();
    }

    /** @return string */
    public function run()
    {
        $req = $this->getRequest();
        $listController = $this->getService(ListController::class);
        $formController = $this->getService(FormController::class);
        $entryController = $this->getService(EntryController::class);

        $this->getService(AssetRegistry::class)->addJsFile('javascripts/bazar.js', true, true);

        $view = $this->arguments[self::URL_VIEW_PARAM];
        $action = $this->arguments[self::URL_ACTION_PARAM];

        $menu = $this->arguments['showmenu'] === '0' ? '' : $this->render('@core/menu.twig', [
            'menuItems' => array_map('trim', explode(',', $this->arguments['showmenu'])),
            'view' => $view,
        ]);

        return $menu . $this->runView($view, $action, $req, $listController, $formController, $entryController);
    }

    /** The body of the action: what the requested view returns, without the menu. */
    private function runView(mixed $view, mixed $action, Request $req, ListController $listController, FormController $formController, EntryController $entryController): string
    {
        switch ($view) {
            case self::VIEW_CREATE:
                if ($this->isWikiHibernated()) {
                    return $this->getMessageWhenHibernated();
                }
                switch ($action) {
                    case self::ACTION_ENTRY_CREATE:
                        return $entryController->create(CurrentRequest::input($req, 'form_id') ?? CurrentRequest::input($req, 'id') ?? $this->arguments['id']['locals'][0], $this->arguments['redirecturl']);
                    case self::ACTION_ENTRY_EDIT:
                        return $entryController->update($this->requestedTag($req));
                    case self::ACTION_ENTRY_DELETE:
                        if (!$this->getService(RequestGuard::class)->linkIsSigned($req)) {
                            return $this->render('@core/alert-message.twig', ['type' => 'danger', 'message' => _t('CSRF_TOKEN_FAIL_ERROR')]);
                        }

                        return (string)$entryController->delete(CurrentRequest::input($req, 'tag'), true);
                    case self::ACTION_PUBLIER:
                        return $entryController->publish(CurrentRequest::input($req, 'tag'), true);
                    case self::ACTION_PAS_PUBLIER:
                        return $entryController->publish(CurrentRequest::input($req, 'tag'), false);
                    case self::ACTION_CHOOSE_FORM:
                        return $entryController->selectForm();
                    default:
                        if (!empty($this->arguments['id']['locals'])) {
                            if (count($this->arguments['id']['locals']) > 1) {
                                return $entryController->selectForm($this->arguments['id']['locals']);
                            }

                            return $entryController->create($this->arguments['id']['locals'][0], $this->arguments['redirecturl']);
                        }

                        return $entryController->selectForm();
                }

                // no break
            case self::VIEW_FORMS:
                switch ($action) {
                    case self::ACTION_FORM_CREATE:
                        if ($this->isWikiHibernated()) {
                            return $this->getMessageWhenHibernated();
                        }

                        return $formController->create();
                    case self::ACTION_FORM_EDIT:
                        if ($this->isWikiHibernated()) {
                            return $this->getMessageWhenHibernated();
                        }

                        return $formController->update($req->query->get('formid'));
                    case self::ACTION_FORM_DELETE:
                        if ($this->isWikiHibernated()) {
                            return $this->getMessageWhenHibernated();
                        }

                        return $formController->delete($req->query->get('formid'));
                    case self::ACTION_FORM_CONFIRM_DELETE:
                    case self::ACTION_FORM_CONFIRM_EMPTY:
                        if ($this->isWikiHibernated()) {
                            return $this->getMessageWhenHibernated();
                        }

                        return $this->render('@core/forms/forms_confirm.twig', [
                            'type' => ($action == self::ACTION_FORM_CONFIRM_DELETE) ? 'delete' : 'empty',
                        ]);
                    case self::ACTION_FORM_EMPTY:
                        if ($this->isWikiHibernated()) {
                            return $this->getMessageWhenHibernated();
                        }

                        return $formController->empty($req->query->get('formid'));
                    case self::ACTION_FORM_CLONE:
                        if ($this->isWikiHibernated()) {
                            return $this->getMessageWhenHibernated();
                        }

                        return $formController->clone($req->query->get('formid'));
                    default:
                        return $formController->displayAll($req->query->get('msg'));
                }

                // no break
            case self::VIEW_SUBSCRIPTIONS:
                switch ($action) {
                    case self::ACTION_SUBSCRIPTION_LIST:
                        return $formController->manageAbonnements($req->query->get('formid'));
                    case self::ACTION_SUBSCRIPTION_ADD:
                        if ($req->query->get('type') === 'following') {
                            return $formController->addFollowing($req->query->get('formid'), $req->query->get('actor'));
                        }

                        // no break
                    case self::ACTION_SUBSCRIPTION_REMOVE:
                        if ($req->query->get('type') === 'followers') {
                            return $formController->removeFollower($req->query->get('formid'), $req->query->get('actor'));
                        }

                        return $formController->removeFollowing($req->query->get('formid'), $req->query->get('actor'));

                    case self::ACTION_ABONNEMENT_SYNC:
                        return $formController->syncActorPosts($req->query->get('formid'), $req->query->get('actor'));
                    case self::ACTION_SUBSCRIPTION_ACCEPT:
                        return $formController->acceptFollower($req->query->get('formid'), $req->request->getString('actor'));
                    default:
                        return $formController->displayAll($req->query->get('msg'));
                }

                // no break
            case self::VIEW_LISTS:
                switch ($action) {
                    case self::ACTION_LIST_CREATE:
                        if ($this->isWikiHibernated()) {
                            return $this->getMessageWhenHibernated();
                        }

                        return $listController->create();
                    case self::ACTION_LIST_EDIT:
                        if ($this->isWikiHibernated()) {
                            return $this->getMessageWhenHibernated();
                        }

                        return $listController->update($req->query->get('listid'));
                    case self::ACTION_LIST_DELETE:
                        if ($this->isWikiHibernated()) {
                            return $this->getMessageWhenHibernated();
                        }

                        return $listController->delete($req->query->get('listid'));
                    default:
                        return $listController->displayAll();
                }

                // no break
            case self::VIEW_IMPORT:
                return $this->callAction('entryimport', $this->arguments);
            case self::VIEW_EXPORT:
                return $this->callAction('entryexport', $this->arguments);
            case self::VIEW_SEARCH:
            case self::VIEW_DEFAULT:
            default:
                switch ($action) {
                    case self::ACTION_ENTRY_VIEW:
                        return $entryController->view($this->requestedTag($req), CurrentRequest::input($req, 'time', ''));
                    case self::ACTION_SEARCH:
                    default:
                        $formScreen = $this->formScreenFor($view, $action, $req);
                        if ($formScreen !== null) {
                            $this->getService(Redirector::class)->redirect($formScreen);
                        }
                        $this->arguments['search'] = true;

                        return $this->callAction('entrylist', array_merge(
                            ['pagination' => self::SEARCH_PAGINATION],
                            $this->arguments,
                            ['id' => $this->arguments['id']['locals']],
                        ));
                }
        }
    }

    /** Where the search over one form now lives: its own screen, which carries the display switch (ticket 63). */
    private function formScreenFor(mixed $view, mixed $action, Request $req): ?string
    {
        $ids = $this->arguments['id']['locals'] ?? [];
        if ($view !== self::VIEW_SEARCH || $action !== self::ACTION_SEARCH || !is_array($ids) || count($ids) !== 1) {
            return null;
        }
        $form = $this->getService(FormManager::class)->getOne((string)reset($ids));
        $tag = (string)($form['tag'] ?? '');
        if ($tag === '' || strcasecmp($tag, $this->getService(PageContext::class)->getTag()) === 0) {
            return null;
        }
        $urlFormatter = $this->getService(UrlFormatter::class);
        $params = $urlFormatter->currentQuery();
        unset($params[self::URL_VIEW_PARAM], $params[self::URL_ACTION_PARAM], $params['id'], $params['form_id']);

        return $urlFormatter->href('', $tag, $params, false);
    }

    /** The entry tag the request asks for, or an empty string when it is anything but a string. */
    private function requestedTag(Request $req): string
    {
        $tag = CurrentRequest::input($req, 'tag');

        return is_string($tag) ? $tag : '';
    }
}
