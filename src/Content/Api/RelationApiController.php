<?php

namespace YesWiki\Content\Api;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use YesWiki\Content\Controller\EntryController;
use YesWiki\Content\Service\EntryCreation;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Core\ApiResponse;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Service\UrlFormatter;

class RelationApiController extends YesWikiController
{
    /**
     * List qrcode relations (ticket 14, formerly yeswiki-extension-qrcode's own ApiController) -- pairs of Bazar entries linked via {{qrscan}}'s paired QR-code scanning flow.
     */
    #[Route('/api/relations/{type}', methods: ['GET'], options: ['acl' => ['public']])]
    public function getAllRelations(string $type = 'contact'): ApiResponse
    {
        $entryCache = [];
        $options = [
            'formsIds' => $this->getService(\YesWiki\Kernel\Service\RuntimeConfig::class)['qrcode_config']['relation_form_id'],
        ];
        $query = $this->getService(EntryController::class)
                ->formatQuery(empty($type) ? [] : ['query' => ['bf_relation' => $type]], $_GET);
        if (!empty($query)) {
            $options['queries'] = $query;
        }
        $entries = $this->getService(EntryManager::class)->search($options, true, true);
        foreach ($entries as $k => $e) {
            foreach (['entry1' => 'bf_fiche1', 'entry2' => 'bf_fiche2'] as $key => $field) {
                $tag = (string)($e[$field] ?? '');
                if (!array_key_exists($tag, $entryCache)) {
                    $entryCache[$tag] = $tag !== '' && $this->getService(AclService::class)->hasAccess('read', $tag)
                        ? $this->getService(EntryManager::class)->getOne($tag)
                        : null;
                }
                $entries[$k][$key] = $entryCache[$tag];
            }
        }

        return new ApiResponse(empty($entries) ? null : $entries);
    }

    /** Create a qrcode relation entry linking two scanned Bazar entries the visitor may read (ticket 14). */
    #[Route('/api/relations', methods: ['POST'], options: ['acl' => ['public']])]
    public function createRelation(): ApiResponse
    {
        foreach (['bf_fiche1', 'bf_fiche2'] as $field) {
            $tag = $_POST[$field] ?? '';
            if (!is_string($tag)) {
                throw new BadRequestHttpException();
            }
            if ($tag !== '') {
                $this->denyAccessUnlessGranted('read', $tag);
            }
        }
        $formId = $this->getService(\YesWiki\Kernel\Service\RuntimeConfig::class)['qrcode_config']['relation_form_id'];
        $this->getService(EntryCreation::class)->denyUnlessOpen((string)$formId);
        $entry = $this->getService(EntryManager::class)->create(
            $formId,
            $_POST,
            false,
            $_SERVER['HTTP_SOURCE_URL'] ?? null
        );
        if (!$entry) {
            throw new BadRequestHttpException();
        }

        return new ApiResponse(
            ['success' => $this->getService(UrlFormatter::class)->href('', $entry['tag'])],
            Response::HTTP_CREATED
        );
    }
}
