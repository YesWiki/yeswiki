<?php

namespace YesWiki\Render\Action;

use YesWiki\Content\Service\ContentTypeResolver;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Core\YesWikiAction;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Routing\ReservedTags;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\PerformableArguments;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Kernel\Service\WikiUrls;
use YesWiki\Render\Service\ContentInfo;
use YesWiki\Render\Service\TemplateEngine;

/** `{{editbar}}` -- converted from the procedural actions/barreredaction.php by ticket 06. */
class EditBarAction extends YesWikiAction implements RegisteredAction
{
    public static function performableName(): string
    {
        return 'editbar';
    }

    /** The bar of a Content for whoever reads it: each link is there when the visitor may follow it. */
    public function run(): string
    {
        $arguments = $this->getService(PerformableArguments::class);
        $context = $this->getService(PageContext::class);
        $page = (string)$arguments->get('page');
        $acls = $this->getService(AclService::class);
        if (($page === '' && ReservedTags::isReserved($context->getTag())) || $context->getRawMethod() === 'revisions') {
            return '';
        }

        $content = $page === '' ? $context->getPage() : $this->getService(PageManager::class)->getOne($page);
        $page = $page === '' ? (string)$context->getTag() : $page;
        $info = $this->getService(ContentInfo::class);
        $options = $info->links($page, !empty($content), WikiUrls::absoluteUrl());
        if (!empty($content) && $acls->hasAccess('read', $page)) {
            $body = is_array($content['body'] ?? null) ? $content['body'] : [];
            $pages = $this->getService(PageManager::class);
            $options += $info->facts((string)$pages->getOwner($page), $this->getService(ContentTypeResolver::class)->formFor($page), $body['updated_at'] ?? $content['time'] ?? null)
                + ['createdAt' => $info->moment($body['created_at'] ?? $pages->getCreateTime($page))];
            $suggestions = $this->getService(Suggestions::class);
            if ($suggestions->mayDecide($page)) {
                $options['suggestionCount'] = $suggestions->countToDecideOn($page);
                $options['linksuggestions'] = $this->getService(UrlFormatter::class)->href('suggestions', $page);
            }
        }
        if ($options === []) {
            return '';
        }

        return $this->getService(TemplateEngine::class)->renderSafely('@core/' . ($arguments->get('template') ?: 'barreredaction_basic.twig'), $options + [
            'page' => $page,
            'linkpage' => $this->getService(UrlFormatter::class)->href('', $page),
            'class' => trim('footer ' . $arguments->get('class')),
            'userIsOwner' => $acls->isOwner($page),
            'userIsAdmin' => $acls->isAdmin(),
            'userIsAdminOrOwner' => $acls->isAdmin() || $acls->isOwner($page),
        ]) . " <!-- /.footer -->\n";
    }
}
