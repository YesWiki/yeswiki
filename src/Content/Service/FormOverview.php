<?php

namespace YesWiki\Content\Service;

use YesWiki\Content\Entity\ContentTypeSchema;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\Guard;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Search\Service\SearchIndexQuery;

/** Every form with what its line in the list says about it. */
class FormOverview
{
    public function __construct(
        private readonly FormManager $formManager,
        private readonly HibernationService $hibernationService,
        private readonly AclService $aclService,
        private readonly Guard $guard,
        private readonly ExportLinks $exportLinks,
        private readonly SearchIndexQuery $searchIndexQuery,
        private readonly EntryCreation $creation,
    ) {
    }

    /**
     * @return array{systemForms: array<string, mixed>, forms: array<string, mixed>, userIsAdmin: bool, isWikiHibernated: bool}
     */
    public function all(): array
    {
        $values = [];
        foreach ($this->formManager->getAll() as $form) {
            $values[$form['id']] = $this->describe($form);
        }

        $systemForms = array_filter($values, fn ($form) => $form['isSystem']);
        $declaredOrder = array_flip(ContentTypeSchema::types());
        uasort(
            $systemForms,
            fn ($a, $b) => ($declaredOrder[$a['contentType']] ?? PHP_INT_MAX) <=> ($declaredOrder[$b['contentType']] ?? PHP_INT_MAX)
        );

        return [
            'systemForms' => $this->withStats($systemForms),
            'forms' => $this->withStats(array_filter($values, fn ($form) => !$form['isSystem'])),
            'userIsAdmin' => $this->aclService->isAdmin(),
            'isWikiHibernated' => $this->hibernationService->isWikiHibernated(),
        ];
    }

    /**
     * One form, described the way its line in the list is.
     *
     * @param array<string, mixed> $form
     *
     * @return array<string, mixed>
     */
    public function one(array $form): array
    {
        $described = $this->withStats([$form['id'] => $this->describe($form)]);

        return $described[$form['id']];
    }

    /**
     * @param array<string, mixed> $form
     *
     * @return array<string, mixed>
     */
    private function describe(array $form): array
    {
        $hibernated = $this->hibernationService->isWikiHibernated();
        $contentType = $form[ContentTypeSchema::CONTENT_TYPE] ?? null;

        return [
            'tag' => (string)($form['tag'] ?? ''),
            'title' => $form['label'],
            'description' => $form['description'],
            'canEdit' => !$hibernated && $this->guard->isAllowed('saisie_formulaire'),
            'canDelete' => !$hibernated && $this->aclService->isAdmin(),
            'isActivityPubEnabled' => $form['activitypub_enable'] === '1',
            'exports' => $this->exportLinks->forForm($form),
            'bookmarklet' => $form['entry_bookmarklet'] ?? null,
            'isSystem' => ContentTypeSchema::isBuiltIn($contentType),
            'contentType' => $contentType,
            'createLabel' => _t(match ($contentType) {
                ContentTypeSchema::TYPE_USER => 'USERSTABLE_CREATE_USER',
                ContentTypeSchema::TYPE_FILE => 'FORMS_ADD_FILE',
                ContentTypeSchema::TYPE_PAGE => 'ACEDITOR_NEWPAGE',
                default => 'FORMS_ADD_ENTRY',
            }),
            'canProposeContent' => $this->creation->mayPropose($form),
            'canCreateContent' => ContentCreator::supports($contentType) && $this->creation->isOpenTo($form),
        ];
    }

    /**
     * @param array<string, mixed> $forms
     *
     * @return array<string, mixed>
     */
    private function withStats(array $forms): array
    {
        $stats = $this->searchIndexQuery->contentStats();

        foreach ($forms as $id => $form) {
            $found = ($form['isSystem'] ?? false)
                ? ($stats['byType'][(string)($form['contentType'] ?? '')] ?? null)
                : ($stats['byForm'][(string)$id] ?? null);
            $forms[$id]['stats'] = $found ?? [
                'count' => $stats['total'] > 0 ? 0 : null,
                'last' => '',
            ];
        }

        return $forms;
    }
}
