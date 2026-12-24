<?php

namespace YesWiki\Content\Api;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\DuplicationManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\PageOperationsService;
use YesWiki\Content\Service\RevisionView;
use YesWiki\Core\ApiResponse;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Identity\Service\GroupOperationsService;
use YesWiki\Identity\Service\Guard;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Render\Service\PageLayout;

class PageApiController extends YesWikiController
{
    /** The comment ACL that means "nobody", as ClaimHandler wrote it before ticket 35. */
    private const COMMENTS_CLOSED = 'comments-closed';

    /** The most pages one call returns when the caller asks for a page of them. */
    private const MAX_PAGE_SIZE = 1000;

    /** Pages the visitor may read, keyed by tag; `limit`/`offset` page through them, `fields=tag` leaves the bodies out. */
    #[Route('/api/pages', options: ['acl' => ['public']])]
    public function getAllPages(Request $request): ApiResponse
    {
        $dbService = $this->getService(DbService::class);
        $readable = $this->getService(AclService::class)->readableFilter();
        $columns = $request->query->get('fields') === 'tag' ? 'tag' : '*';
        $limit = min($request->query->getInt('limit'), self::MAX_PAGE_SIZE);
        $offset = max(0, $request->query->getInt('offset'));

        $sql = "SELECT {$columns} FROM {$dbService->prefixTable('pages')}"
            . " WHERE latest = 'Y' AND parent = '' AND {$dbService->quoteIdentifier('type')} = ?"
            . ($readable->isEmpty() ? '' : ' AND ' . $readable->sql)
            . ' ORDER BY tag ASC'
            . ($limit > 0 ? " LIMIT {$limit} OFFSET {$offset}" : '');
        $pages = $dbService->loadAll($sql, [PageType::PAGE, ...$readable->params]);

        $guard = $this->getService(Guard::class);
        $pagesWithTag = [];
        foreach ($pages as $page) {
            $pagesWithTag[$page['tag']] = $columns === '*' ? $guard->checkAcls($page, $page['tag']) : $page;
        }

        return new ApiResponse(empty($pagesWithTag) ? null : $pagesWithTag);
    }

    #[Route('/api/pages/{tag}', methods: ['GET'], options: ['acl' => ['public']])]
    public function getPage(Request $request, string $tag): ApiResponse
    {
        $this->denyAccessUnlessGranted('read', $tag);

        $revision = PageManager::revisionAsked(CurrentRequest::input($request, 'revision'), CurrentRequest::input($request, 'time'));
        $showsHistory = $revision !== null || CurrentRequest::input($request, 'includeDiff');
        if ($showsHistory && $this->getService(AclService::class)->readsOnlyThroughALink($tag)) {
            throw new AccessDeniedHttpException();
        }

        $page = $this->getService(PageManager::class)->getOne($tag, $revision);
        if (!$page) {
            return new ApiResponse(null, Response::HTTP_NOT_FOUND);
        }
        $page = $this->withoutUnreadableFields($page);

        $revisionView = $this->getService(RevisionView::class);
        $page = $revisionView->rendering($page) + $page;
        if (CurrentRequest::input($request, 'includeDiff')) {
            $page = $revisionView->differences($page) + $page;
        }

        return new ApiResponse($page);
    }

    /**
     * The page with the fields its reader may not read blanked; PageManager already did it for entries and accounts.
     *
     * @param array<string, mixed> $page
     *
     * @return array<string, mixed>
     */
    private function withoutUnreadableFields(array $page): array
    {
        return in_array($page['type'] ?? '', [PageType::PAGE, PageType::FILE, PageType::COMMENT], true)
            ? $this->getService(Guard::class)->checkAcls($page, (string)$page['tag'])
            : $page;
    }

    #[Route('/api/pages/{tag}', methods: ['POST'], options: ['acl' => ['+']])]
    public function savePage(Request $request, string $tag): ApiResponse
    {
        $this->denyAccessUnlessGranted('write', $tag);

        $body = $request->request->get('body');
        if ($body === null) {
            return new ApiResponse(['error' => "'body' should not be empty"], Response::HTTP_BAD_REQUEST);
        }

        $pageManager = $this->getService(PageManager::class);
        $type = $pageManager->getOne($tag, null, true, true) ? $pageManager->typeOf($tag) : PageType::PAGE;
        if (!in_array($type, [PageType::PAGE, PageType::COMMENT], true) && !$this->getService(AclService::class)->isAdmin()) {
            return new ApiResponse(['error' => _t('PAGE_IS_STRUCTURED_USE_ITS_EDITOR')], Response::HTTP_FORBIDDEN);
        }
        try {
            $pageManager->save($tag, [PageBody::CONTENT => strval($body)]);
        } catch (\InvalidArgumentException $e) {
            return new ApiResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $page = $pageManager->getOne($tag);

        return new ApiResponse($page ? $this->withoutUnreadableFields($page) : $page, Response::HTTP_OK);
    }

    /** Sets layout keys of a page's Metadata, checked by the rules of its edit screen, an empty value removing its key. */
    #[Route('/api/pages/{tag}/metadatas', methods: ['POST'], options: ['acl' => ['+']])]
    public function savePageMetadatas(Request $request, string $tag): ApiResponse
    {
        $this->denyAccessUnlessGranted('write', $tag);

        $metadatas = $request->request->all('metadatas');
        if (empty($metadatas)) {
            return new ApiResponse(['error' => "'metadatas' should not be empty"], Response::HTTP_BAD_REQUEST);
        }

        try {
            $changes = $this->getService(PageLayout::class)->checked($metadatas, $tag);
        } catch (AccessDeniedException $refused) {
            return new ApiResponse(['error' => $refused->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (\InvalidArgumentException $invalid) {
            return new ApiResponse(['error' => $invalid->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $pageManager = $this->getService(PageManager::class);
        $pageManager->setMetadata($tag, $changes);

        return new ApiResponse($pageManager->getMetadata($tag), Response::HTTP_OK);
    }

    #[Route('/api/pages/{tag}/duplicate', methods: ['POST'], options: ['acl' => ['@admins']])]
    public function duplicatePage(Request $request, string $tag): ApiResponse
    {
        $this->denyAccessUnlessAdmin();
        $duplicationManager = $this->getService(DuplicationManager::class);
        try {
            $duplicationManager->importDistantContent($tag, $request);
        } catch (\Throwable $th) {
            return new ApiResponse($th->getMessage(), Response::HTTP_FORBIDDEN);
        }

        return new ApiResponse($request->request->all(), Response::HTTP_OK);
    }

    public function deletePage(string $tag): ApiResponse
    {
        $pageManager = $this->getService(PageManager::class);
        $pageOperationsService = $this->getService(PageOperationsService::class);
        $dbService = $this->getService(DbService::class);

        $result = [
            'notDeleted' => [$tag],
        ];
        $code = Response::HTTP_INTERNAL_SERVER_ERROR;
        try {
            $page = $pageManager->getOne($tag, null, false);
            if (empty($page)) {
                $code = Response::HTTP_NOT_FOUND;
            } else {
                $tag = isset($page['tag']) ? $page['tag'] : $tag;
                $result['notDeleted'] = [$tag];
                if ($this->getService(AclService::class)->isOwner($tag) || $this->getService(AclService::class)->isAdmin()) {
                    $done = $pageOperationsService->delete($tag);
                    if (!$done || !empty($pageManager->getOne($tag, null, false))) {
                        $code = Response::HTTP_INTERNAL_SERVER_ERROR;
                    } else {
                        $result['deleted'] = [$tag];
                        unset($result['notDeleted']);
                        $code = Response::HTTP_OK;
                    }
                } else {
                    $code = Response::HTTP_UNAUTHORIZED;
                }
            }
        } catch (\Throwable $th) {
            try {
                $page = $pageManager->getOne($tag, null, false);
                $result['error'] = $th->getMessage();
                if (!empty($page)) {
                    $code = Response::HTTP_INTERNAL_SERVER_ERROR;
                } else {
                    $code = Response::HTTP_OK;
                    unset($result['notDeleted']);
                    $result['deleted'] = [$tag];
                }
            } catch (\Throwable $th) {
                $code = Response::HTTP_INTERNAL_SERVER_ERROR;
                $result['error'] = $th->getMessage();
            }
        }

        return new ApiResponse($result, $code);
    }

    #[Route('/api/pages/{tag}/delete', methods: ['POST'], options: ['acl' => ['+']])]
    public function deletePageViaPostMethod(string $tag): ApiResponse
    {
        $result = [];
        $code = Response::HTTP_INTERNAL_SERVER_ERROR;
        try {
            $csrfTokenChecker = $this->getService(CsrfTokenChecker::class);
            $csrfTokenChecker->checkToken('main', 'POST', 'csrfToken', false);
        } catch (TokenNotFoundException $th) {
            $code = Response::HTTP_UNAUTHORIZED;
            $result = [
                'notDeleted' => [$tag],
                'error' => $th->getMessage(),
            ];
        } catch (\Throwable $th) {
            $code = Response::HTTP_INTERNAL_SERVER_ERROR;
            $result = [
                'notDeleted' => [$tag],
                'error' => $th->getMessage(),
            ];
        }

        return (empty($result))
            ? $this->deletePage($tag)
            : new ApiResponse($result, $code);
    }

    /** Take ownership of an ownerless plain page the caller may already read and write. */
    #[Route('/api/pages/{tag}/claim', methods: ['POST'], options: ['acl' => ['+']])]
    public function claimPage(string $tag): ApiResponse
    {
        $pageManager = $this->getService(PageManager::class);
        if (empty($pageManager->getOne($tag))) {
            return new ApiResponse(['error' => _t('NOT_FOUND')], Response::HTTP_NOT_FOUND);
        }

        $user = $this->getService(AuthenticationService::class)->getLoggedUser();
        if (empty($user['name'])) {
            return new ApiResponse(['error' => _t('LOGIN_NO_CONNECTED_USER')], Response::HTTP_UNAUTHORIZED);
        }
        if (!empty($pageManager->getOwner($tag))) {
            return new ApiResponse(['error' => _t('YW_PAGE_ALREADY_OWNED')], Response::HTTP_CONFLICT);
        }
        $aclService = $this->getService(AclService::class);
        $writeAcl = $aclService->load($tag, 'write');
        if ($pageManager->typeOf($tag) !== PageType::PAGE || $writeAcl === null || !$aclService->check($writeAcl['list'], (string)$user['name'], true, $tag) || !$aclService->hasAccess('read', $tag, (string)$user['name'])) {
            return new ApiResponse(['error' => _t('DENY_WRITE')], Response::HTTP_FORBIDDEN);
        }

        $pageManager->setOwner($tag, (string)$user['name']);

        return new ApiResponse([
            'success' => _t('YW_YOU_ARE_NOW_OWNER_OF_PAGE'),
            'owner' => (string)$user['name'],
        ], Response::HTTP_OK, ['HX-Refresh' => 'true']);
    }

    /** Open or close comments on a page (ticket 35, was `/PageName/claim&action=opencomments`). */
    #[Route('/api/pages/{tag}/comments-access', methods: ['POST'], options: ['acl' => ['+']])]
    public function setCommentsAccess(string $tag, Request $request): ApiResponse
    {
        $aclService = $this->getService(AclService::class);
        if (!$aclService->isAdmin() && !$aclService->isOwner($tag)) {
            return new ApiResponse(['error' => _t('LOGIN_NOT_AUTORIZED')], Response::HTTP_FORBIDDEN);
        }
        if (empty($this->getService(PageManager::class)->getOne($tag))) {
            return new ApiResponse(['error' => _t('NOT_FOUND')], Response::HTTP_NOT_FOUND);
        }

        $access = trim((string)$request->request->get('access', ''));
        if ($access === 'closed') {
            $aclService->save($tag, 'comment', self::COMMENTS_CLOSED);

            return new ApiResponse(['success' => _t('YW_COMMENTS_ARE_NOW_CLOSED')]);
        }

        $groups = $this->getService(GroupOperationsService::class)->getAll();
        if ($access !== '+' && !in_array($access, $groups, true)) {
            return new ApiResponse(['error' => _t('YW_PROBLEM_WITH_ACLS_LIST')], Response::HTTP_BAD_REQUEST);
        }

        $aclService->save($tag, 'comment', $access);

        return new ApiResponse(['success' => _t('YW_COMMENTS_ARE_NOW_OPEN')]);
    }

    /** A page's body as XML, with its `{{action}}` calls rendered (ticket 35, was `/PageName/xml`). */
    #[Route('/api/pages/{tag}/xml', methods: ['GET'], options: ['acl' => ['public']])]
    public function getPageAsXml(string $tag): Response
    {
        $declaration = '<?xml version="1.0" encoding="' . YW_CHARSET . '"?>';
        $headers = ['Content-Type' => 'text/xml; charset=' . YW_CHARSET];

        $page = $this->getService(PageManager::class)->getOne($tag);

        if (empty($page) || !$this->getService(AclService::class)->hasAccess('read', $tag)) {
            return new Response($declaration, Response::HTTP_OK, $headers);
        }

        return new Response(
            $declaration . $this->getService(MarkdownFormatterService::class)->renderActionsOnly(
                PageBody::content($page['body'] ?? [])
            ),
            Response::HTTP_OK,
            $headers
        );
    }
}
