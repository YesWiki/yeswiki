<?php

namespace YesWiki\Aceditor;

use YesWiki\Aceditor\Service\ActionsBuilderService;
use YesWiki\Core\Service\PageManager;
use YesWiki\Core\YesWikiAction;
use YesWiki\Security\Controller\SecurityController;

class AceditorAction extends YesWikiAction
{
    public function formatArguments($args): array
    {
        return [
            'name' => $args['name'] ?? 'aceditor',
            'value' => $args['value'] ?? '',
            'required' => $args['required'] ?? null,
            'placeholder' => $args['placeholder'] ?? '',
            'rows' => $args['rows'] ?? 3,
            'maxChars' => $args['maxChars'] ?? null,
            'tempTag' => $args['tempTag'] ?? null, // used in new entry form
            'saveButton' => $this->formatBoolean($args['saveButton'] ?? null, false),
        ];
    }

    private static $dataWritten = false;

    public function run(): string
    {
        $firstEditor = !self::$dataWritten;
        self::$dataWritten = true;

        return $this->render('@aceditor/aceditor.twig', [
            'actionsBuilderData' => $this->getService(ActionsBuilderService::class)->getData(),
            'pageTags' => $firstEditor ? $this->getService(PageManager::class)->getReadablePageTags() : [],
            'writeData' => $firstEditor,
            'saveValue' => SecurityController::EDIT_PAGE_SUBMIT_VALUE,
        ]);
    }
}
