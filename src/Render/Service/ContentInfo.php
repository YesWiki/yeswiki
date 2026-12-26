<?php

namespace YesWiki\Render\Service;

use Carbon\Carbon;
use Psr\Container\ContainerInterface;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\FavoritesManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Content\Service\TagRename;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\LanguageService;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\UrlFormatter;

/** What `_content-info.twig` shows of a Content: who made it and when, and the links this visitor may follow. */
class ContentInfo
{
    /** What the edit button says, by what the row is (ticket 63). */
    private const EDIT_LABELS = [
        PageType::PAGE => 'TEMPLATE_EDIT_THIS_PAGE',
        PageType::COMMENT => 'TEMPLATE_EDIT_THIS_PAGE',
        PageType::ENTRY => 'TEMPLATE_EDIT_THIS_ENTRY',
        PageType::USER => 'TEMPLATE_EDIT_THIS_ACCOUNT',
        PageType::FILE => 'TEMPLATE_EDIT_THIS_FILE',
        PageType::FORM => 'TEMPLATE_EDIT_THIS_FORM',
        PageType::LIST => 'TEMPLATE_EDIT_THIS_LIST',
    ];

    public function __construct(private readonly ContainerInterface $container)
    {
    }

    /**
     * The addresses this visitor may follow, each by its own right; `$returnTo` is where an edit leads back, if anywhere.
     *
     * @return array<string, mixed>
     */
    public function links(string $page, bool $exists, string $returnTo): array
    {
        $acls = $this->container->get(AclService::class);
        $suggestions = $this->container->get(Suggestions::class);
        $pages = $this->container->get(PageManager::class);
        $urls = $this->container->get(UrlFormatter::class);
        $user = $this->container->get(AuthenticationService::class)->getLoggedUser();
        $type = $pages->typeOf($page) ?? PageType::PAGE;
        $changeable = !$this->container->get(HibernationService::class)->isWikiHibernated();
        $links = [];

        $mayEdit = $acls->mayEditContent($page);
        if ($changeable && !$this->isEditingThisPage($page) && ($mayEdit || $suggestions->offeredOn($page))) {
            $links['linkedit'] = $urls->href('edit', $page, $returnTo === '' ? [] : ['incomingurl' => $returnTo], false);
            $links['suggests'] = !$mayEdit;
            $links['editLabel'] = _t($mayEdit ? self::EDIT_LABELS[$type] ?? 'TEMPLATE_EDIT_THIS_PAGE' : 'SUGGEST_A_CHANGE');
        }
        if (!$exists) {
            return $links;
        }

        if ($acls->hasAccess('read', $page) && !$acls->readsOnlyThroughALink($page)) {
            $links['linkrevisions'] = $urls->href('revisions', $page);
            $links['linkshare'] = $urls->href('share', $page);
        }
        if ($changeable && $acls->isAdmin()) {
            $links['linkduplicate'] = $urls->href('duplicate', $page);
        }

        $owner = (string)$pages->getOwner($page);
        if ($changeable && ($acls->isOwner($page) || $acls->isAdmin())) {
            $links['linkacls'] = $urls->href('acls', $page);
            $links['linkdeletepage'] = $urls->href('deletepage', $page);
            if (in_array($type, TagRename::RENAMEABLE, true)) {
                $links['linkrename'] = $urls->href('rename', $page);
            }
            $links['owner'] = match (true) {
                $acls->isOwner($page) => _t('TEMPLATE_OWNER') . ' : ' . _t('TEMPLATE_YOU'),
                $owner !== '' => _t('TEMPLATE_OWNER') . ' : ' . $owner,
                default => _t('TEMPLATE_NO_OWNER'),
            } . ' - ' . _t('TEMPLATE_PERMISSIONS');
        } elseif ($changeable && !empty($user) && $owner === '' && $type === PageType::PAGE && $acls->hasAccess('write', $page) && $acls->hasAccess('read', $page)) {
            $links['linkclaim'] = $urls->href('', 'api/pages/' . rawurlencode($page) . '/claim', [], false);
        }

        $favorites = $this->container->get(FavoritesManager::class);
        if (!empty($user) && $favorites->areFavoritesActivated()) {
            $links['currentuser'] = $user['name'];
            $links['isUserFavorite'] = $favorites->isUserFavorite($user['name'], $page);
        }

        return $links;
    }

    /**
     * Who made the Content, with which form, and when it was last changed.
     *
     * @param array<string, mixed>|null $form
     *
     * @return array{author: string, contentLabel: string, contentUrl: string, updatedAt: string|null}
     */
    public function facts(string $owner, ?array $form, mixed $updatedAt): array
    {
        $formTag = (string)($form['tag'] ?? '');

        return [
            'author' => $owner === '' || filter_var($owner, FILTER_VALIDATE_IP) ? _t('BAZ_ANONYME') : $owner,
            'contentLabel' => (string)($form['label'] ?? ''),
            'contentUrl' => $formTag !== '' && $this->container->get(AclService::class)->hasAccess('read', $formTag)
                ? $this->container->get(UrlFormatter::class)->href('', $formTag, [], false)
                : '',
            'updatedAt' => $this->moment($updatedAt),
        ];
    }

    /** Whether the request being served is the edit screen *of this page*. */
    private function isEditingThisPage(string $page): bool
    {
        $pageContext = $this->container->get(PageContext::class);

        return $pageContext->getMethod() === 'edit' && $page === $pageContext->getTag();
    }

    /** A stored timestamp as a date and a time of day in the reader's language: "4 juillet 2026 19:54". */
    public function moment(mixed $stamp): ?string
    {
        if (!is_string($stamp) || trim($stamp) === '') {
            return null;
        }

        try {
            $moment = Carbon::parse($stamp);
            $moment->locale($this->container->get(LanguageService::class)->preferredLanguage());

            return $moment->isoFormat('LLL');
        } catch (\Throwable) {
            return null;
        }
    }
}
