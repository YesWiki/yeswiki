<?php

namespace YesWiki\Content\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use YesWiki\Content\Field\FileField;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\ProposedEntries;
use YesWiki\Content\Service\SuggestionReview;
use YesWiki\Core\DashboardShell;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Action\LoginAction;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\Flash;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;

/** `/dashboard/proposals/<id>`: a proposed entry, whole and editable, for whoever publishes or refuses it. */
class ProposalController extends YesWikiController
{
    use DashboardShell;

    public const ROUTE = 'dashboard/proposals';

    #[Route('/dashboard/proposals/{id}', methods: ['GET', 'POST'], options: ['acl' => ['public']])]
    public function review(string $id): Response
    {
        $urls = $this->getService(UrlFormatter::class);
        if (empty($this->getService(AuthenticationService::class)->getLoggedUser())) {
            return new RedirectResponse($urls->href('', 'user', [LoginAction::RETURN_PARAM => $urls->href('', self::ROUTE . '/' . $id)], false));
        }
        $proposals = $this->getService(ProposedEntries::class);
        $proposal = $proposals->find($id);
        $form = $proposal === null ? null : $this->getService(FormManager::class)->getOne($proposal['form']);
        if ($proposal === null || empty($form)) {
            return $this->backToTheList(static fn () => Flash::warning(_t('PROPOSAL_GONE')));
        }
        if (!$proposals->mayDecide($proposal)) {
            throw new AccessDeniedHttpException(_t('PROPOSAL_NOT_ALLOWED'));
        }

        $this->getService(PageContext::class)->setTag($proposal['resource']);
        $shown = $proposal['data'];
        $error = '';
        $message = '';
        $request = $this->getService(CurrentRequest::class)->get();
        if ($request->isMethod('POST')) {
            $posted = $request->request->all();
            $message = mb_substr(trim($request->request->getString('review_message')), 0, 2000);
            try {
                $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
                $version = $request->request->getInt('review_version');
                $outcome = $request->request->getString('review_decision') === 'refuse'
                    ? $proposals->refuse($id, $version, $message)
                    : $proposals->accept($id, $version, $posted, $message);
                if ($outcome === SuggestionReview::ACCEPTED) {
                    Flash::success(_t('PROPOSAL_ACCEPTED'));

                    return new RedirectResponse($urls->href('', (string)($proposals->closed($id)['entry'] ?? ''), null, false));
                }
                if ($outcome !== SuggestionReview::CHANGED) {
                    return $this->backToTheList(static fn () => $outcome === SuggestionReview::REFUSED ? Flash::success(_t('PROPOSAL_REFUSED')) : Flash::warning(_t('PROPOSAL_GONE')));
                }
                $proposal = $proposals->find($id) ?? $proposal;
                $shown = $proposal['data'];
                $error = htmlspecialchars(_t('PROPOSAL_CHANGED'));
            } catch (TokenNotFoundException|\Exception $failed) {
                $error = $failed->getMessage();
                $shown = array_merge($shown, $posted);
                foreach ($form['prepared'] as $field) {
                    if ($field instanceof FileField && !empty($posted[$field->getPropertyName() . '_url'])) {
                        $shown[(string)$field->getPropertyName()] = $posted[$field->getPropertyName() . '_url'];
                    }
                }
            }
        }

        $parent = $proposal['parent'] === '' ? null : $this->getService(EntryManager::class)->getOne($proposal['parent']);
        $templates = $this->getService(TemplateEngine::class);

        return new Response($templates->renderPage($templates->render('@core/dashboard/proposal.twig', $this->dashboardShell(SuggestionsController::ROUTE, [
            'proposal' => array_diff_key($proposal, ['data' => true]),
            'form' => $form,
            'parentTitle' => (string)($parent['title'] ?? $proposal['parent']),
            'locked' => $proposals->lockedLabels($form, $proposal['data']),
            'renderedInputs' => $this->getService(EntryController::class)->getRenderedInputs($form, $shown),
            'error' => $error === '' ? '' : $templates->render('@core/alert-message.twig', ['type' => 'warning', 'message' => $error]),
            'message' => $message,
        ]))));
    }

    /** @param callable(): void $say */
    private function backToTheList(callable $say): RedirectResponse
    {
        $say();

        return new RedirectResponse($this->getService(UrlFormatter::class)->href('', SuggestionsController::ROUTE, null, false));
    }
}
