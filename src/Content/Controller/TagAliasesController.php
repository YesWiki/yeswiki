<?php

namespace YesWiki\Content\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use YesWiki\Content\Service\TagRename;
use YesWiki\Core\DashboardShell;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\Flash;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;

/** `/admin/aliases`: the former addresses of renamed Contents, to free, keep for good or put back on the usual time (webdav 22). */
class TagAliasesController extends YesWikiController
{
    use DashboardShell;

    public const ROUTE = 'admin/aliases';

    /** The aliases, and what a Free, Keep or Limit button asked. */
    #[Route('/admin/aliases', methods: ['GET', 'POST'], options: ['acl' => ['@admins']])]
    public function index(): Response
    {
        $renames = $this->getService(TagRename::class);
        $request = $this->getService(CurrentRequest::class)->get();
        if ($request->isMethod('POST')) {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
            $tag = (string)$request->request->get('tag', '');
            $done = match ((string)$request->request->get('do', '')) {
                'free' => $renames->free($tag) ? _t('ALIASES_FREED', ['tag' => $tag]) : _t('ALIASES_STILL_REWRITING', ['tag' => $tag]),
                'keep' => $renames->keep($tag, true) ? _t('ALIASES_KEPT', ['tag' => $tag]) : null,
                'limit' => $renames->keep($tag, false) ? _t('ALIASES_LIMITED', ['tag' => $tag]) : null,
                default => null,
            };
            if ($done !== null) {
                Flash::success($done);
            }

            return new RedirectResponse($this->getService(UrlFormatter::class)->href('', self::ROUTE));
        }

        $this->getService(PageContext::class)->setTag(self::ROUTE);
        $templates = $this->getService(TemplateEngine::class);

        return new Response($templates->renderPage($templates->render('@core/admin/aliases.twig', $this->dashboardShell(self::ROUTE, [
            'aliases' => $renames->aliases(),
            'days' => $renames->aliasDays(),
        ]))));
    }
}
