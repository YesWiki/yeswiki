<?php

namespace YesWiki\Content\Handler;

use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Core\YesWikiHandler;
use YesWiki\Identity\Service\AclOptions;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Identity\Service\ShareLinks;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Performable\RegisteredHandler;
use YesWiki\Kernel\Service\Flash;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\Redirector;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\LinkRenderer;

/** `/PageName/acls` -- who may read, write and comment a page, and who owns it. */
class AclsHandler extends YesWikiHandler implements RegisteredHandler
{
    public static function performableName(): string
    {
        return 'acls';
    }

    public function run(): string
    {
        $pageContext = $this->getService(PageContext::class);
        $aclService = $this->getService(AclService::class);
        $page = $pageContext->getPage();
        $tag = $pageContext->getTag();

        if (!$page || !($aclService->isOwner() || $aclService->isAdmin())) {
            return $this->renderFullPage('@core/alert-message.twig', [
                'type' => 'danger',
                'message' => _t('YW_CANNOT_CHANGE_ACLS'),
            ]);
        }

        $shareable = ShareLinks::supports((string)$this->getService(PageManager::class)->typeOf($tag));
        if ($shareable && $this->getRequest()->request->has('share_link_action')) {
            return $this->changeShareLinks($tag);
        }
        if ($this->getRequest()->isMethod('POST')) {
            return $this->save($tag, !empty($page['parent']));
        }

        $options = $this->getService(AclOptions::class);
        $suggestible = empty($page['parent']) && Suggestions::supports((string)$this->getService(PageManager::class)->typeOf($tag));
        $privileges = [AclOptions::READ, AclOptions::WRITE, ...(empty($page['parent']) ? [AclOptions::COMMENT] : []), ...($suggestible ? [AclOptions::SUGGEST] : [])];
        $acls = [];
        $choices = [];
        foreach ($privileges as $privilege) {
            $acls[$privilege] = $aclService->load($tag, $privilege)['list'] ?? '';
            $choices[$privilege] = $options->for($privilege);
        }

        if ($suggestible && trim($acls[AclOptions::SUGGEST] ?? '') === '') {
            $acls[AclOptions::SUGGEST] = AclOptions::SUGGESTIONS_CLOSED;
        }

        return $this->renderFullPage('@core/handlers/acls.twig', [
            'privileges' => $privileges,
            'pageLink' => $this->getService(LinkRenderer::class)->linkToPage($tag),
            'acls' => $acls,
            'options' => $choices,
            'users' => array_column($this->getService(UserManager::class)->getAll(['name']), 'name'),
            'shareable' => $shareable,
            'links' => $shareable ? $this->shareLinks($tag) : [],
            'durations' => [...array_keys(ShareLinks::DURATIONS), ShareLinks::UNTIL_DATE, ShareLinks::NEVER],
            'types' => ShareLinks::TYPES,
            'defaultDuration' => ShareLinks::DEFAULT_DURATION,
            'hibernated' => $this->getService(HibernationService::class)->isWikiHibernated(),
        ]);
    }

    /** @return list<array<string, mixed>> the page's links with their address, for the screen */
    private function shareLinks(string $tag): array
    {
        $links = $this->getService(ShareLinks::class);

        return array_map(
            static fn (array $link): array => $link + ['address' => $links->address($tag, $link['id']), 'expired' => $links->isExpired($link)],
            $links->of($tag)
        );
    }

    /** Creates, extends or revokes a share link, then comes back to the rights screen. */
    private function changeShareLinks(string $tag): string
    {
        $links = $this->getService(ShareLinks::class);
        $post = $this->getRequest()->request;
        $id = $post->getString('share_link_id');

        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
            switch ($post->getString('share_link_action')) {
                case 'create':
                    $links->create($tag, $post->getString('share_link_name'), $post->getString('duration'), $post->getString('date'), $post->getString('share_link_type', ShareLinks::READ));
                    Flash::success(_t('SHARE_LINK_CREATED'));
                    break;
                case 'extend':
                    $links->extend($tag, $id, $post->getString('duration'), $post->getString('date'));
                    Flash::success(_t('SHARE_LINK_EXTENDED'));
                    break;
                case 'revoke':
                    $links->revoke($tag, $id);
                    Flash::success(_t('SHARE_LINK_REVOKED'));
                    break;
            }
        } catch (TokenNotFoundException|\Exception $failed) {
            Flash::error($failed->getMessage());
        }

        return $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('acls', $tag));
    }

    private function save(string $tag, bool $hasParent): string
    {
        $redirector = $this->getService(Redirector::class);
        $back = $this->getService(UrlFormatter::class)->href();

        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
            $post = $this->getRequest()->request;
            $this->getService(AclService::class)->saveMany($tag, [
                AclOptions::READ => (string)$post->get('read_acl', ''),
                AclOptions::WRITE => (string)$post->get('write_acl', ''),
                AclOptions::COMMENT => $hasParent ? '' : (string)$post->get('comment_acl', ''),
            ] + ($post->has('suggest_acl') ? [AclOptions::SUGGEST => (string)$post->get('suggest_acl')] : []));
            $message = _t('YW_ACLS_UPDATED');

            $newOwner = trim((string)$post->get('newowner', ''));
            if ($newOwner !== '') {
                $this->getService(PageManager::class)->setOwner($tag, $newOwner);
                $message .= _t('YW_NEW_OWNER') . $newOwner;
            }
            Flash::success($message);
        } catch (TokenNotFoundException|\Exception $failed) {
            Flash::error($failed->getMessage());
        }

        return $redirector->redirect($back);
    }
}
