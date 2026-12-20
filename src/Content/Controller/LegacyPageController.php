<?php

namespace YesWiki\Content\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use YesWiki\Content\Entity\RetiredPages;
use YesWiki\Content\Service\PageManager;
use YesWiki\Core\YesWikiController;
use YesWiki\Core\YesWikiKernel;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\ShareLinks;
use YesWiki\Kernel\Exception\ExitException;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\ActionRunner;
use YesWiki\Render\Service\BoostedNavigation;
use YesWiki\Render\Service\CoreAssets;
use YesWiki\Render\Service\Performer;
use YesWiki\Render\Service\TemplateEngine;
use YesWiki\Render\Service\ThemeManager;

/**
 * Adapter so ordinary wiki tag/method pages (Performer-dispatched actions/handlers/formatters - unchanged, see Wiki::Method()) go through the same HttpKernel/event pipeline as the attribute-routed api/doc controllers (see Wiki::handleWithHttpKernel()), instead of the echo-straight-to-stdout dispatch this used to be.
 */
class LegacyPageController extends YesWikiController
{
    public function __invoke(Request $request): Response
    {
        $tag = $request->attributes->get('_tag');
        $method = $request->attributes->get('_method');

        $token = $request->query->all()[ShareLinks::PARAMETER] ?? null;
        if (is_string($token)) {
            return $this->enterThroughALink((string)$tag, (string)$method, $token);
        }

        $revision = PageManager::revisionAsked($_REQUEST['revision'] ?? null, $_REQUEST['time'] ?? null);
        if ($revision !== null && $this->getService(AclService::class)->readsOnlyThroughALink((string)$tag)) {
            throw new AccessDeniedHttpException(_t('SHARE_LINK_NO_HISTORY'));
        }

        $this->getService(PageContext::class)->assignPage($this->getService(PageManager::class)->getOne($tag, $revision));

        $boosted = $this->getService(BoostedNavigation::class);

        if ($boosted->isBoosted() && !$boosted->fingerprintMatches()) {
            return $boosted->fullLoadResponse();
        }

        $retired = $this->retiredPage((string)$tag, (string)$method, $request);
        if ($retired !== null) {
            return $retired;
        }

        $performer = $this->getService(Performer::class);
        if ((string)$method !== '' && !$performer->exists((string)$method, 'handler')) {
            throw new NotFoundHttpException();
        }

        $this->getService(CoreAssets::class)->register();

        ob_start();
        try {
            echo $performer->run($method, 'handler', []);
        } catch (ExitException $th) {
            ob_end_clean();

            if (YesWikiKernel::isCli() && $th->location !== null) {
                return new Response('', Response::HTTP_FOUND, ['Location' => $th->location]);
            }

            return $this->toResponse(YesWikiKernel::isCli() ? '' : $th->getMessage(), $boosted);
        }

        return $this->toResponse((string)ob_get_clean(), $boosted);
    }

    /**
     * Actions/handlers (Wiki::Redirect(), and many others) still redirect the old way: a raw header('Location: ...') call.
     */
    private function toResponse(string $content, ?BoostedNavigation $boosted = null): Response
    {
        foreach (headers_list() as $header) {
            if (stripos($header, 'Location:') === 0) {
                $target = trim(substr($header, \strlen('Location:')));

                if ($boosted?->isBoosted()) {
                    return $boosted->fullLoadResponse($target);
                }

                return new Response('', Response::HTTP_FOUND, ['Location' => $target]);
            }
        }

        if ($boosted?->isBoosted() && !$boosted->hasRenderedAPage()) {
            return $boosted->fullLoadResponse();
        }

        return new Response($content);
    }

    /** Sends the visitor to the page's plain address with the link remembered, or says the link is closed. */
    private function enterThroughALink(string $tag, string $method, string $token): Response
    {
        if ($this->getService(ShareLinks::class)->enter($tag, $token)) {
            return new Response('', Response::HTTP_FOUND, [
                'Location' => $this->getService(UrlFormatter::class)->href($method === 'show' ? '' : $method, $tag, null, false),
            ]);
        }
        $this->getService(CoreAssets::class)->register();

        return new Response(
            $this->getService(TemplateEngine::class)->renderFullPage('@core/share-link-closed.twig'),
            Response::HTTP_GONE,
            ['X-Robots-Tag' => 'noindex, nofollow']
        );
    }

    /** A page Doryphore ran the wiki from goes to the screen doing its job; `BazaR` with a bazar view in the query is still answered. */
    private function retiredPage(string $tag, string $method, Request $request): ?Response
    {
        $screen = RetiredPages::screenFor($tag);
        if ($screen === null || !in_array($method, ['', 'show', 'iframe'], true) || $this->getService(PageManager::class)->getOne($tag) !== null) {
            return null;
        }
        $query = $request->query;
        if (strcasecmp($tag, 'BazaR') === 0 && ($query->has('view') || $query->has('action') || $query->has('id') || $query->has('form_id'))) {
            $this->getService(CoreAssets::class)->register();
            $content = (string)$this->getService(ActionRunner::class)->action('bazar', ['showmenu' => '0']);
            $themeManager = $this->getService(ThemeManager::class);

            return $method === 'iframe'
                ? new Response($themeManager->renderIframe($content))
                : $this->toResponse($themeManager->renderPage($content), $this->getService(BoostedNavigation::class));
        }

        return new Response('', Response::HTTP_FOUND, ['Location' => $this->getService(UrlFormatter::class)->href('', $screen[0], $screen[1], false)]);
    }
}
