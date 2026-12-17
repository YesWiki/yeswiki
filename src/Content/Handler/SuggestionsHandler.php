<?php

namespace YesWiki\Content\Handler;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use YesWiki\Content\Service\SuggestionReview;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Core\YesWikiHandler;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Kernel\Performable\RegisteredHandler;
use YesWiki\Kernel\Service\Flash;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\Redirector;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\LinkRenderer;

/** `/PageName/suggestions`: the changes waiting on a page, read and decided by whoever may write it. */
class SuggestionsHandler extends YesWikiHandler implements RegisteredHandler
{
    public static function performableName(): string
    {
        return 'suggestions';
    }

    public function run(): string
    {
        $tag = (string)$this->getService(PageContext::class)->getTag();
        if (!$this->getService(Suggestions::class)->mayDecide($tag)) {
            throw new AccessDeniedHttpException(_t('SUGGESTIONS_NOT_ALLOWED'));
        }

        $request = $this->getRequest();
        if (!$request->isMethod('POST')) {
            return $this->screen($tag, $request->query->getString('suggestion'));
        }

        $post = $request->request;
        $id = $post->getString('review_suggestion');
        $message = mb_substr(trim($post->getString('review_message')), 0, 2000);
        $posted = $post->all();
        $ticked = $post->getString('review_decision') === 'publish' ? array_values(array_filter((array)($posted['review_keep'] ?? []), 'is_string')) : [];
        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
            $outcome = $this->getService(SuggestionReview::class)->decide($tag, $id, $post->getInt('review_version'), $post->getInt('review_revision'), $ticked, $posted, $message);
        } catch (TokenNotFoundException|\Exception $failed) {
            return $this->screen($tag, $id, $failed->getMessage(), $message, $posted);
        }

        if ($outcome === SuggestionReview::CHANGED) {
            return $this->screen($tag, $id, _t('SUGGESTION_CHANGED'), $message);
        }
        if ($outcome === SuggestionReview::CONFLICT) {
            return $this->screen($tag, $id, _t('SUGGESTION_NEW_CONFLICT'), $message, $posted);
        }

        match ($outcome) {
            SuggestionReview::ACCEPTED => Flash::success(_t('SUGGESTION_ACCEPTED')),
            SuggestionReview::REFUSED => Flash::success(_t('SUGGESTION_REFUSED')),
            SuggestionReview::GONE => Flash::warning(_t('SUGGESTION_GONE')),
        };
        $more = $this->getService(Suggestions::class)->countToDecideOn($tag) > 0;

        return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href($more ? 'suggestions' : '', $tag));
    }

    /** @param array<string, mixed> $posted what the reviewer had typed */
    private function screen(string $tag, string $id, string $error = '', string $message = '', array $posted = []): string
    {
        $review = $this->getService(SuggestionReview::class);
        $pending = array_values(array_filter(
            $this->getService(Suggestions::class)->of($tag),
            static fn (array $one): bool => $review->isVisible($tag, $one)
        ));
        $chosen = $id === '' && count($pending) === 1 ? $pending[0] : null;
        foreach ($pending as $one) {
            $chosen = $one['id'] === $id ? $one : $chosen;
        }

        return $this->renderFullPage('@core/handlers/suggestions.twig', [
            'pageLink' => $this->getService(LinkRenderer::class)->linkToPage($tag),
            'pending' => $pending,
            'chosen' => $chosen,
            'review' => $chosen === null ? null : $review->show($tag, $chosen, $posted),
            'error' => $error !== '' ? $error : ($id !== '' && $chosen === null ? _t('SUGGESTION_GONE') : ''),
            'message' => $message,
            'texts' => is_array($posted['texts'] ?? null) ? array_filter($posted['texts'], 'is_string') : [],
            'hibernated' => $this->getService(HibernationService::class)->isWikiHibernated(),
        ]);
    }
}
