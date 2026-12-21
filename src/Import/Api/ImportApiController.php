<?php

namespace YesWiki\Import\Api;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Routing\Attribute\Route;
use YesWiki\Core\ApiResponse;
use YesWiki\Core\YesWikiController;
use YesWiki\Import\Service\ImporterManager;

class ImportApiController extends YesWikiController
{
    /** Sync every configured data source, for a webhook or an external cron. */
    #[Route('/api/import/sync', methods: ['GET'], options: ['acl' => ['public']])]
    public function sync(): ApiResponse
    {
        $params = $this->getService(ParameterBagInterface::class);
        $expectedSecret = $params->has('sync_secret') ? $params->get('sync_secret') : '';
        if (!$this->sharesSecret(is_scalar($expectedSecret) ? (string)$expectedSecret : '', (string)$this->getRequest()->headers->get('secret', ''))) {
            return new ApiResponse(['error' => 'Unauthorized'], 401);
        }

        $importerManager = $this->getService(ImporterManager::class);
        $dataSources = $params->has('dataSources') ? $params->get('dataSources') : [];

        $results = [];
        foreach ((is_array($dataSources) ? $dataSources : []) as $source => $sourceOptions) {
            $results[$source] = $importerManager->syncByHand((string)$source, $sourceOptions)['result'];
        }

        return new ApiResponse($results);
    }
}
