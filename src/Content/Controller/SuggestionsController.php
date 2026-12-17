<?php

namespace YesWiki\Content\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\ProposedEntries;
use YesWiki\Content\Service\SuggestedFields;
use YesWiki\Content\Service\SuggestionReview;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Core\DashboardShell;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Action\LoginAction;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\Flash;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;

/** `/dashboard/suggestions`: what the reader has to decide, and what became of what they suggested. */
class SuggestionsController extends YesWikiController
{
    use DashboardShell;

    public const ROUTE = 'dashboard/suggestions';

    #[Route('/dashboard/suggestions', methods: ['GET', 'POST'], options: ['acl' => ['public']])]
    public function index(): Response
    {
        $urls = $this->getService(UrlFormatter::class);
        $me = $this->getService(AuthenticationService::class)->getLoggedUser()['name'] ?? '';
        if ($me === '') {
            return new RedirectResponse($urls->href('', 'user', [LoginAction::RETURN_PARAM => $urls->href('', self::ROUTE)], false));
        }
        $suggestions = $this->getService(Suggestions::class);
        $request = $this->getService(CurrentRequest::class)->get();
        if ($request->isMethod('POST')) {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
            $proposal = $request->request->getString('proposal');
            try {
                if ($proposal !== '') {
                    $this->getService(ProposedEntries::class)->withdraw($proposal) ? Flash::success(_t('PROPOSAL_WITHDRAWN')) : Flash::warning(_t('PROPOSAL_GONE'));
                } else {
                    $suggestions->withdraw($request->request->getString('tag')) ? Flash::success(_t('SUGGESTION_WITHDRAWN')) : Flash::warning(_t('SUGGESTION_GONE'));
                }
            } catch (\Exception $failed) {
                Flash::error($failed->getMessage());
            }

            return new RedirectResponse($urls->href('', self::ROUTE));
        }

        $known = $this->getService(SuggestedFields::class);
        $described = fn (array $one): array => $one + [
            'title' => $this->title($one['tag']),
            'fields' => $this->labels($one['tag'], array_values(array_filter(
                array_map('strval', array_keys($one['suggestion']['fields'])),
                static fn (string $name): bool => $known->isReadable($one['tag'], $name)
            ))),
        ];
        $mine = array_values(array_filter($suggestions->pending(), static fn (array $one): bool => $one['suggestion']['by'] === $me));

        $proposals = $this->getService(ProposedEntries::class);
        $placed = fn (array $one): array => array_diff_key($one, ['data' => true]) + [
            'where' => $one['parent'] === '' ? $this->formLabel($one['form']) : $this->title($one['parent']),
        ];

        $this->getService(PageContext::class)->setTag(self::ROUTE);
        $templates = $this->getService(TemplateEngine::class);

        return new Response($templates->renderPage($templates->render('@core/dashboard/suggestions.twig', $this->dashboardShell(self::ROUTE, [
            'toDecide' => array_map($described, $suggestions->toDecide()),
            'minePending' => array_map(fn (array $one): array => $described($one) + ['editable' => $suggestions->offeredOn($one['tag']) || $suggestions->mayDecide($one['tag'])], $mine),
            'mineClosed' => array_map(fn (array $one): array => $one + [
                'title' => $this->title($one['tag']),
                'kept' => $this->labels($one['tag'], $one['suggestion']['kept']),
                'dropped' => $this->labels($one['tag'], $one['suggestion']['dropped']),
            ], $suggestions->myClosed()),
            'proposalsToDecide' => array_map($placed, $proposals->toDecide()),
            'myProposals' => array_map($placed, $proposals->mine()),
            'myClosedProposals' => array_map(fn (array $one): array => $one + ['where' => $this->formLabel($one['form'])], $proposals->myClosed()),
            'keptDays' => Suggestions::CLOSED_KEPT_DAYS,
        ]))));
    }

    private function formLabel(string $formId): string
    {
        return (string)($this->getService(FormManager::class)->getOne($formId)['label'] ?? '');
    }

    /** The title of a page the reader may read, else its name. */
    private function title(string $tag): string
    {
        if (!$this->getService(AclService::class)->hasAccess('read', $tag)) {
            return $tag;
        }
        $title = $this->getService(PageManager::class)->getOne($tag)['body']['title'] ?? '';

        return is_string($title) && trim($title) !== '' ? $title : $tag;
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function labels(string $tag, array $names): array
    {
        return array_map(fn (string $name): string => $this->getService(SuggestionReview::class)->label($tag, $name), $names);
    }
}
